<?php

namespace App\Support;

class ImageUploadRules
{
    // SCRUM-182/TT-10.8: single source of truth for the size/MIME limits shared by every image
    // upload endpoint (counsellor avatar/cover, organization logo, user avatar), so the four
    // FormRequests don't each hardcode their own copy of the same magic numbers. There's no way
    // to literally share this with the frontend's client-side check (different runtime), but
    // resources/js/Constants/imageUploadLimits.js mirrors these exact values -- keep both in sync
    // if either changes.
    public const MAX_SIZE_KB = 2048;

    public const ALLOWED_MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    // SCRUM-506: post images, report evidence and how-to step images use the same raster-only list
    // (never svg, which can carry script, and no gif -- nothing in the product allows it for these)
    // at the 10 MB limit the document uploads already use.
    public const ATTACHMENT_MAX_SIZE_KB = 10240;

    // SCRUM-506 (security review): at most this many files in one request (PHP post_max_size=64M).
    public const MAX_FILES = 10;

    public static function rules(): array
    {
        return [
            'nullable',
            'file',
            'mimes:'.implode(',', self::ALLOWED_MIMES),
            'max:'.self::MAX_SIZE_KB,
        ];
    }

    // SCRUM-506: the rule for ONE attached image. 'mimes' checks the server-detected type (finfo),
    // never the client's claimed type or file name.
    public static function attachmentRules(): array
    {
        return [
            'file',
            'mimes:'.implode(',', self::ALLOWED_MIMES),
            'max:'.self::ATTACHMENT_MAX_SIZE_KB,
        ];
    }

    // SCRUM-506: an optional list of attached images under $key. The wildcard needs the dot
    // ("files.*") -- "files*" is a literal key Laravel never matches, so its rule never ran.
    public static function attachments(string $key = 'files'): array
    {
        return [
            $key => ['nullable', 'array', 'max:'.self::MAX_FILES],
            $key.'.*' => self::attachmentRules(),
        ];
    }
}
