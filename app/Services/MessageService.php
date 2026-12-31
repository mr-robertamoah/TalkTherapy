<?php

namespace App\Services;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Guardianship\EnsureMinorHasActiveGuardianAction;
use App\Actions\Message\CreateMessageAction;
use App\Actions\Message\DeleteMessageAction;
use App\Actions\Message\DeleteMessageForMeAction;
use App\Actions\Message\EnsureCanDeleteMessageForSelfAction;
use App\Actions\Message\EnsureCanSendMessageToForAction;
use App\Actions\Message\EnsureCanSendMessageToRecepientAction;
use App\Actions\Message\EnsureCanUpdateMessageAction;
use App\Actions\Message\EnsureConfidentialMessageHasRecipientAction;
use App\Actions\Message\EnsureIsFromUserAction;
use App\Actions\Message\EnsureMessageDataIsValidAction;
use App\Actions\Message\EnsureMessageExistsAction;
use App\Actions\Message\EnsureMessageTopicBelongsToItsTherapyAction;
use App\Actions\Message\EnsureReplyIsInSameConversationAction;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Actions\Message\ResolveTherapyMessageRecipientAction;
use App\Actions\Message\UpdateMessageAction;
use App\Actions\Suspension\EnsureCanActAsCounsellorAction;
use App\Actions\Suspension\EnsureTherapyCounsellorIsAvailableAction;
use App\Actions\Therapy\EnsureTherapyCanProceedAction;
use App\DTOs\CreateMessageDTO;
use App\DTOs\GetDiscussionMessagesDTO;
use App\DTOs\GetSessionMessagesDTO;
use App\DTOs\GetTherapyTopicMessagesDTO;
use App\Enums\PaginationEnum;
use App\Events\MessageDeletedEvent;
use App\Events\MessageSentEvent;
use App\Events\MessageUpdatedEvent;
use App\Http\Resources\MessageResource;
use App\Models\AdminContentAccess;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;
use App\Support\AdminAuthority;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Class MessageService
 *
 * This service handles messaging between users or counsellors for sessions and discussions.
 */
class MessageService extends Service
{
    /**
     * Gets messages for a particular session (public or private)
     *
     * @return array|AnonymousResourceCollection
     */
    public function getSessionMessages(GetSessionMessagesDTO $getSessionMessagesDTO)
    {
        $user = $getSessionMessagesDTO->user;

        // SCRUM-74: a null $user must deny by default. The previous `$user?->isNotAdmin() && ...`
        // form short-circuited to null (falsy) whenever $user was null, so this guard clause was
        // silently skipped entirely for an unauthenticated caller -- it never actually denied
        // anyone, it just never ran.
        if (! $user) {
            return [];
        }

        // SCRUM-220/TT-7.5a: also enforces the strict payment gate for the therapy's own client
        // (PER_SESSION-payable, scoped to this specific session; PER_THERAPY-payable, scoped to
        // the parent therapy) -- consolidated here from what used to be a bare participant check,
        // since a strict-gated therapy's chat would otherwise stay reachable through this
        // endpoint even when the main page correctly blocks it (EnsureUserHasAccessToTherapyAction).
        //
        // TT-7.5b-b3/SCRUM-267: the session's own start_time is the late-joiner exemption's
        // comparison point here -- this fetches a WHOLE session's worth of messages at once, so
        // "does this content predate my join" is answered at the session level, not per message.
        if (! EnsureUserCanAccessTherapyContentAction::new()->execute(
            $getSessionMessagesDTO->session?->for,
            $user,
            $getSessionMessagesDTO->session,
            $getSessionMessagesDTO->session?->start_time
        )) {
            return [];
        }

        $query = $getSessionMessagesDTO->session->messages()
            ->withTrashed()
            // SCRUM-205: MessageResource reads files, the replied-to message and the recipient of
            // every row -- loaded in batches, not one query per message.
            ->with(['therapyTopic', 'from', 'to', 'files', 'replying'])
            // Scoped to the requesting counsellor's own id -- never eager-loaded at all for a
            // client viewer, so their message list never even queries message_notes
            // (SCRUM-203/TT-2.3b; isolation guarantee mirrors GetOwnMessageNoteAction's own
            // counsellor_id scope).
            ->when($user->counsellor, function ($query) use ($user) {
                $query->with(['notes' => fn ($q) => $q->where('counsellor_id', $user->counsellor->id)]);
            })
            ->when($getSessionMessagesDTO->like, function ($query) use ($getSessionMessagesDTO, $user) {
                $query->whereLike($getSessionMessagesDTO->like, $user);
            })
            ->when($getSessionMessagesDTO->topicId, function ($query) use ($getSessionMessagesDTO) {
                $query->whereTherapyTopicId($getSessionMessagesDTO->topicId);
            })
            ->when($getSessionMessagesDTO->replyId, function ($query) use ($getSessionMessagesDTO) {
                $query->whereReplyId($getSessionMessagesDTO->replyId);
            });

        // Every message here is scoped through this single session (session->messages()), so
        // its `for` (and, for a GroupTherapy, that GroupTherapy's `users` anonymity pivot) is
        // identical for every row -- resolve it once and share the same instance across all of
        // them, rather than letting each Message independently re-resolve for/for.for/users.
        $session = $getSessionMessagesDTO->session;
        $session->loadMissing('for');
        if ($session->for instanceof GroupTherapy) {
            $session->for->loadMissing('users');
        }

        $messages = $query->latest()->paginate(
            PaginationEnum::preferencesPagination->value
        );
        $messages->getCollection()->each(fn (Message $message) => $message->setRelation('for', $session));

        // SCRUM-360
        RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::SESSION_MESSAGES, $session, $session->for, page: $messages->currentPage());

        return MessageResource::collection($messages);
    }

    /**
     * Gets messages for a particular discussion
     *
     * @return array|AnonymousResourceCollection
     */
    public function getDiscussionMessages(GetDiscussionMessagesDTO $getDiscussionMessagesDTO)
    {
        $user = $getDiscussionMessagesDTO->user;

        // SCRUM-74: same null-user-defaults-to-allow bug pattern as getSessionMessages(), fixed
        // for consistency/defense-in-depth even though this route already sits behind auth:sanctum.
        // Also guard a null discussion (bad/nonexistent discussionId) explicitly, rather than
        // falling through to a crash on ->messages() below.
        if (! $user || ! $getDiscussionMessagesDTO->discussion) {
            return [];
        }

        if (
            ! AdminAuthority::over($user, $getDiscussionMessagesDTO->discussion) &&
            $getDiscussionMessagesDTO->discussion->isNotParticipant($user->counsellor)
        ) {
            return [];
        }

        $query = $getDiscussionMessagesDTO->discussion->messages()
            ->withTrashed()
            ->with(['from', 'to', 'files', 'replying'])
            ->when($user->counsellor, function ($query) use ($user) {
                $query->with(['notes' => fn ($q) => $q->where('counsellor_id', $user->counsellor->id)]);
            })
            ->when($getDiscussionMessagesDTO->like, function ($query) use ($getDiscussionMessagesDTO, $user) {
                $query->whereLike($getDiscussionMessagesDTO->like, $user);
            })
            ->when($getDiscussionMessagesDTO->replyId, function ($query) use ($getDiscussionMessagesDTO) {
                $query->whereReplyId($getDiscussionMessagesDTO->replyId);
            });

        $messages = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);

        // SCRUM-360
        RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::DISCUSSION_MESSAGES, $getDiscussionMessagesDTO->discussion, $getDiscussionMessagesDTO->discussion, page: $messages->currentPage());

        return MessageResource::collection($messages);
    }

    // The topic's sessions (of its own therapy) whose content $user may read -- one check per distinct session.
    /** @return array<int, int> */
    private function readableTopicSessionIds(TherapyTopic $topic, Therapy|GroupTherapy|null $therapy, User $user): array
    {
        if (! $therapy) {
            return [];
        }

        $sessionIds = $topic->messages()->withTrashed()->where('messages.for_type', Session::class)->distinct()->pluck('messages.for_id');
        $access = EnsureUserCanAccessTherapyContentAction::new();

        return $therapy->sessions()->whereKey($sessionIds)->get()
            ->filter(fn (Session $session) => $access->execute($therapy, $user, $session, $session->start_time))
            ->modelKeys();
    }

    /**
     * Gets messages for a particular therapy topic
     *
     * @return array|AnonymousResourceCollection
     */
    public function getTherapyTopicMessages(GetTherapyTopicMessagesDTO $getTherapyTopicMessagesDTO)
    {
        if (! $getTherapyTopicMessagesDTO->topic) {
            return [];
        }

        $topicable = $getTherapyTopicMessagesDTO->topic->topicable;
        $therapy = $topicable instanceof Therapy || $topicable instanceof GroupTherapy ? $topicable : null;
        $user = $getTherapyTopicMessagesDTO->user;

        // SCRUM-74: same null-user-defaults-to-allow bug pattern as getSessionMessages().
        if (! $user) {
            return [];
        }

        // SCRUM-598 (review): a session asked for is one of the topic's own therapy, or nothing is read.
        $session = null;

        if ($getTherapyTopicMessagesDTO->sessionId) {
            $session = $therapy?->sessions()->whereKey($getTherapyTopicMessagesDTO->sessionId)->first();

            if (! $session) {
                return [];
            }
        }

        // SCRUM-220/TT-7.5a: see getSessionMessages()'s identical comment -- same shared check,
        // same reason. TT-7.5b-b3/SCRUM-267: same session-level late-joiner comparison point too.
        // SCRUM-587: with no session asked for, the topic's own therapy is judged (an administrator's read is decided on
        // it, never on a missing one).
        if (! EnsureUserCanAccessTherapyContentAction::new()->execute($therapy, $user, $session, $session?->start_time)) {
            return [];
        }

        // SCRUM-598 (review): with no session asked for, a topic's messages span several sessions -- only those of the
        // sessions the viewer may read (each judged as getSessionMessages() would), plus any outside a session.
        $readableSessionIds = $session ? null : $this->readableTopicSessionIds($getTherapyTopicMessagesDTO->topic, $therapy, $user);

        $query = $getTherapyTopicMessagesDTO->topic->messages()
            ->withTrashed()
            // A topic's messages can span several sessions, so (unlike getSessionMessages())
            // there's no single shared `for` instance to reuse here -- eager-load the nested
            // for.for (Session -> Therapy) in one batched query instead of letting each message
            // resolve it independently. TherapyTopic's topicable relation (TherapyTrait) is
            // technically polymorphic across Therapy/GroupTherapy, but no current write path
            // (TherapyTopicController::createTherapyTopic() resolves via Therapy::find()) ever
            // creates one for a GroupTherapy, so `for.for` is a Therapy in practice today --
            // if that ever changes, this eager-load also needs GroupTherapy's `users` pivot
            // (see Session::hidesIdentityOf()) to avoid reintroducing this same N+1.
            ->with(['for.for', 'from', 'to', 'files', 'replying'])
            ->when($user->counsellor, function ($query) use ($user) {
                $query->with(['notes' => fn ($q) => $q->where('counsellor_id', $user->counsellor->id)]);
            })
            ->when($getTherapyTopicMessagesDTO->like, function ($query) use ($getTherapyTopicMessagesDTO, $user) {
                $query->whereLike($getTherapyTopicMessagesDTO->like, $user);
            })
            // SCRUM-209: messages have no session_id column -- they belong to a session through for_*.
            ->when($getTherapyTopicMessagesDTO->sessionId, function ($query) use ($getTherapyTopicMessagesDTO) {
                $query->where('messages.for_type', Session::class)->where('messages.for_id', $getTherapyTopicMessagesDTO->sessionId);
            })
            ->when($readableSessionIds !== null, function ($query) use ($readableSessionIds) {
                // Old rows with no for_type are kept; anything else in a topic must be on a session the viewer may read
                // (a discussion message tagged with this topic is not shown here -- SCRUM-598 security re-check).
                $query->where(fn ($query) => $query
                    ->whereNull('messages.for_type')
                    ->orWhere(fn ($query) => $query
                        ->where('messages.for_type', Session::class)
                        ->whereIn('messages.for_id', $readableSessionIds)));
            })
            ->when($getTherapyTopicMessagesDTO->replyId, function ($query) use ($getTherapyTopicMessagesDTO) {
                $query->whereReplyId($getTherapyTopicMessagesDTO->replyId);
            });

        $messages = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);

        // SCRUM-360
        RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::TOPIC_MESSAGES, $getTherapyTopicMessagesDTO->topic, $therapy, page: $messages->currentPage());

        return MessageResource::collection($messages);
    }

    public function getMessageReplies(?Message $message, ?User $user)
    {
        if (! $message || ! $this->userCanSeeMessage($message, $user)) {
            return [];
        }

        $query = $message->replies()->withTrashed();
        $replies = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);

        // SCRUM-360
        RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::MESSAGE_REPLIES, $message, page: $replies->currentPage());

        return MessageResource::collection($replies);
    }

    // SCRUM-195: one message, through MessageResource's own per-viewer rules (confidential
    // redaction, anonymity masking) -- how a confidential message's parties get its content, since
    // broadcasts never carry it. Same visibility rule as getMessageReplies().
    public function getMessage(?Message $message, ?User $user): ?MessageResource
    {
        if (! $message || ! $this->userCanSeeMessage($message, $user)) {
            return null;
        }

        // SCRUM-360
        RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::MESSAGE, $message);

        // SCRUM-366: every live message is fetched here, once per open page -- load what the
        // resource reads in one go.
        $message->loadMissing(['from', 'to', 'files', 'replying']);

        return new MessageResource($message);
    }

    // Whether $user may see $message at all, based on whatever it belongs to. Extracted from
    // getMessageReplies() (SCRUM-195) so getMessage() and the messages.{id} channel can't drift
    // from it.
    public function userCanSeeMessage(Message $message, ?User $user): bool
    {
        // SCRUM-74: this previously had NO authorization check at all -- any caller (including,
        // before this route moved behind auth:sanctum, an unauthenticated one) could fetch
        // replies to any message by id. Mirror the same participant checks used by
        // getSessionMessages()/getDiscussionMessages(), based on whatever the parent message
        // belongs to.
        if (! $user) {
            return false;
        }

        // SCRUM-587: no blanket administrator pass any more -- each branch decides an administrator's read on what the
        // message belongs to (AdminAuthority::over, inside EnsureUserCanAccessTherapyContentAction for a session, and
        // AdminAuthority::over for a discussion), so an administrator never reads their own care's messages as one.
        $for = $message->for;

        if ($for instanceof Session) {
            // SCRUM-220/TT-7.5a: see getSessionMessages()'s identical comment -- same shared
            // check, same reason.
            //
            // TT-7.5b-b3/SCRUM-267: unlike getSessionMessages()/getTherapyTopicMessages()
            // above, this concerns ONE specific $message (itself, or its replies), not a whole
            // session's worth of content -- so the late-joiner comparison point here is that
            // message's own created_at, not the session's start_time. A message posted before
            // a member joined stays visible; one posted after is gated normally.
            if (! EnsureUserCanAccessTherapyContentAction::new()->execute($for->for, $user, $for, $message->created_at)) {
                return false;
            }
        } elseif ($for instanceof Discussion) {
            if (! AdminAuthority::over($user, $for) && $for->isNotParticipant($user->counsellor)) {
                return false;
            }
        } else {
            // $for is null (the message's own Session/Discussion has been soft-deleted --
            // Message::for() isn't withTrashed()) or an unexpected type -- deny by default
            // instead of silently falling through to the unguarded query below.
            return false;
        }

        return true;
    }

    /**
     * Creates and broadcasts a message
     */
    public function createMessage(CreateMessageDTO $createMessageDTO): Message
    {
        EnsureIsFromUserAction::new()->execute($createMessageDTO);

        // SCRUM-359: a suspended counsellor can read their conversations but not write in them --
        // judged by the role they hold in the conversation, not the identity they send as (which
        // the client picks).
        $this->ensureCanWriteIn($createMessageDTO->user, $createMessageDTO->for, guardian: false);

        EnsureCanSendMessageToForAction::new()->execute($createMessageDTO);

        // SCRUM-288: nor can anyone in a therapy paused for a missing guardian -- checked after
        // participation (security review), so it can't tell an outsider anything about a session.
        $this->ensureCanWriteIn($createMessageDTO->user, $createMessageDTO->for, suspension: false);

        ResolveTherapyMessageRecipientAction::new()->execute($createMessageDTO);

        EnsureCanSendMessageToRecepientAction::new()->execute($createMessageDTO);

        EnsureConfidentialMessageHasRecipientAction::new()->execute($createMessageDTO);

        EnsureMessageDataIsValidAction::new()->execute($createMessageDTO);

        EnsureReplyIsInSameConversationAction::new()->execute($createMessageDTO);

        EnsureMessageTopicBelongsToItsTherapyAction::new()->execute($createMessageDTO);

        $message = CreateMessageAction::new()->execute($createMessageDTO);

        broadcast(new MessageSentEvent($message))->toOthers();

        return $message;
    }

    /**
     * Updates and broadcasts a message
     */
    public function updateMessage(CreateMessageDTO $createMessageDTO): Message
    {
        EnsureMessageExistsAction::new()->execute($createMessageDTO);

        EnsureCanUpdateMessageAction::new()->execute($createMessageDTO);

        $this->ensureCanWriteIn($createMessageDTO->user, $createMessageDTO->message?->for);

        EnsureMessageDataIsValidAction::new()->execute($createMessageDTO, true);

        EnsureConfidentialMessageHasRecipientAction::new()->execute($createMessageDTO);

        EnsureReplyIsInSameConversationAction::new()->execute($createMessageDTO);

        EnsureMessageTopicBelongsToItsTherapyAction::new()->execute($createMessageDTO);

        $message = UpdateMessageAction::new()->execute($createMessageDTO);

        broadcast(new MessageUpdatedEvent($message))->toOthers();

        return $message;
    }

    /**
     * Deletes and broadcasts the deleted message
     */
    public function deleteMessage(CreateMessageDTO $createMessageDTO): Message
    {
        EnsureMessageExistsAction::new()->execute($createMessageDTO);

        EnsureCanUpdateMessageAction::new()->execute($createMessageDTO);

        $message = DeleteMessageAction::new()->execute($createMessageDTO);

        broadcast(new MessageDeletedEvent($message))->toOthers();

        return $message;
    }

    /**
     * Deletes a message for a particular user/counsellor alone
     */
    public function deleteMessageForMe(CreateMessageDTO $createMessageDTO): Message
    {
        EnsureMessageExistsAction::new()->execute($createMessageDTO);

        EnsureCanDeleteMessageForSelfAction::new()->execute($createMessageDTO);

        $message = DeleteMessageForMeAction::new()->execute($createMessageDTO);

        return $message;
    }

    // The two halves of EnsureTherapyCanProceedAction, which createMessage() runs either side of
    // the participation check; updateMessage() runs both at once.
    private function ensureCanWriteIn(?User $user, mixed $for, bool $suspension = true, bool $guardian = true): void
    {
        if ($for instanceof Discussion && $suspension) {
            EnsureCanActAsCounsellorAction::new()->execute($user?->counsellor);
        }

        if (! $for instanceof Session) {
            return;
        }

        if ($suspension && $guardian) {
            EnsureTherapyCanProceedAction::new()->execute($user, $for->for, includeTarget: false);
        } elseif ($suspension) {
            EnsureTherapyCounsellorIsAvailableAction::new()->execute($user, $for->for, includeTarget: false);
        } elseif ($guardian) {
            EnsureMinorHasActiveGuardianAction::new()->execute($user, $for->for);
        }
    }
}
