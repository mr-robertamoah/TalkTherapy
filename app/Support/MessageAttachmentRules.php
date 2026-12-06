<?php

namespace App\Support;

class MessageAttachmentRules
{
    // SCRUM-506: chat attachments are images plus recorded audio and video (MediaCapture.vue), so they
    // get their own list rather than ImageUploadRules'. Checked against the server-detected type, never
    // the client's claim. Never svg, html or anything else scriptable. Mirrors the media
    // StreamsPrivateDocuments::INLINE_MEDIA_TYPES previews inline for chat, plus audio/x-m4a (the name
    // finfo gives some m4a files).
    public const MAX_SIZE_KB = 10240;

    public const ALLOWED_MIME_TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'video/mp4', 'video/webm', 'video/quicktime',
        'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm', 'audio/mp4', 'audio/x-m4a',
    ];

    // An optional list of attachments under 'files'.
    public static function attachments(): array
    {
        return [
            'files' => ['nullable', 'array'],
            'files.*' => [
                'file',
                'mimetypes:'.implode(',', self::ALLOWED_MIME_TYPES),
                'max:'.self::MAX_SIZE_KB,
            ],
        ];
    }
}
