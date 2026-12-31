<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

// SCRUM-583 (SCRUM-560 M5): the /support page's contact form (support#contact) -- where every "contact support" points.
// mailLine() is the line emails add after saying "contact support": the link, made by the app (an HtmlString, so
// MailText and secured Markdown encoding pass it through as a link; the words are escaped here). The same Markdown link
// form as the layout's own "trouble clicking" line, so the plain-text part reads "[url](url)" there too.
final class SupportPage
{
    public static function url(): string
    {
        return route('support').'#contact';
    }

    public static function mailLine(): HtmlString
    {
        $url = e(self::url());

        return new HtmlString(e(__('mail.support.line')).' ['.$url.']('.$url.')');
    }
}
