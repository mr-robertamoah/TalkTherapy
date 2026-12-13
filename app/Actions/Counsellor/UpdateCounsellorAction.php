<?php

namespace App\Actions\Counsellor;

use App\Actions\Action;
use App\DTOs\FileUploadDTO;
use App\DTOs\UpdateCounsellorDTO;
use App\Services\FileService;

class UpdateCounsellorAction extends Action
{
    public function execute(UpdateCounsellorDTO $updateCounsellorDTO)
    {
        $data = [];

        $fileService = FileService::new();

        if ($updateCounsellorDTO->cover) {
            $oldCover = $updateCounsellorDTO->counsellor->cover;

            $fileData = $fileService->uploadFile(FileUploadDTO::new()->fromArray([
                'disk' => 'public',
                'path' => 'covers',
                'file' => $updateCounsellorDTO->cover,
            ]));

            $file = $fileService->saveFile($updateCounsellorDTO->user, $fileData);
            $updateCounsellorDTO->counsellor->coverFile()->sync([$file->id]);

            if ($oldCover) {
                $fileService->deleteFile($oldCover);
            }
        } elseif ($updateCounsellorDTO->deleteCover && $updateCounsellorDTO->counsellor->cover) {
            $oldCover = $updateCounsellorDTO->counsellor->cover;
            $updateCounsellorDTO->counsellor->coverFile()->sync([]);
            $fileService->deleteFile($oldCover);
        }

        if ($updateCounsellorDTO->avatar) {
            // TODO resize image
            $oldAvatar = $updateCounsellorDTO->counsellor->avatar;

            $fileData = $fileService->uploadFile(FileUploadDTO::new()->fromArray([
                'disk' => 'public',
                'path' => 'avatars',
                'file' => $updateCounsellorDTO->avatar,
            ]));

            $file = $fileService->saveFile($updateCounsellorDTO->user, $fileData);
            $updateCounsellorDTO->counsellor->avatarFile()->sync([$file->id]);

            if ($oldAvatar) {
                $fileService->deleteFile($oldAvatar);
            }
        } elseif ($updateCounsellorDTO->deleteAvatar && $updateCounsellorDTO->counsellor->avatar) {
            $oldAvatar = $updateCounsellorDTO->counsellor->avatar;
            $updateCounsellorDTO->counsellor->avatarFile()->sync([]);
            $fileService->deleteFile($oldAvatar);
        }

        if (! is_null($updateCounsellorDTO->contactVisible)) {
            $data['contact_visible'] = $updateCounsellorDTO->contactVisible;
        }
        if ($updateCounsellorDTO->name) {
            $data['name'] = $updateCounsellorDTO->name;
        }
        if ($updateCounsellorDTO->about) {
            $data['about'] = $updateCounsellorDTO->about;
        }
        if ($updateCounsellorDTO->email) {
            $data['email'] = $updateCounsellorDTO->email;
            $data['email_verified_at'] = null;
        }

        if (
            $updateCounsellorDTO->email == $updateCounsellorDTO->counsellor->user->email &&
            (bool) $updateCounsellorDTO->counsellor->user->email_verified_at
        ) {
            $data['email_verified_at'] = now()->utc();
        }

        if ($updateCounsellorDTO->phone) {
            $data['phone'] = $updateCounsellorDTO->phone;
        }
        if ($updateCounsellorDTO->professionId) {
            $data['profession_id'] = $updateCounsellorDTO->professionId;
        }

        // SCRUM-508: a list that's sent is the whole list -- an empty one clears that kind (the preferences dialog sends
        // all three as they stand); one that isn't sent (the other edit dialogs) leaves it alone.
        if (! is_null($updateCounsellorDTO->selectedCases)) {
            $updateCounsellorDTO->counsellor->cases()->sync($updateCounsellorDTO->selectedCases);
        }
        if (! is_null($updateCounsellorDTO->selectedLanguages)) {
            $updateCounsellorDTO->counsellor->languages()->sync($updateCounsellorDTO->selectedLanguages);
        }
        if (! is_null($updateCounsellorDTO->selectedReligions)) {
            $updateCounsellorDTO->counsellor->religions()->sync($updateCounsellorDTO->selectedReligions);
        }

        $updateCounsellorDTO->counsellor->fill($data);

        if ($updateCounsellorDTO->counsellor->isDirty('email')) {
            // TODO send database and mail notifications for verification
            $updateCounsellorDTO->counsellor->email_verified_at = null;
        }

        $updateCounsellorDTO->counsellor->save();

        return $updateCounsellorDTO->counsellor->refresh();
    }
}
