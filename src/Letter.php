<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use Nolviko\Core\Mail\MailMessage;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;

/** Builds one member's mail: the BBCode text with {username} filled in and the unsubscribe link below it. */
final class Letter
{
    public function __construct(
        private readonly BbcodeRenderer $renderer,
        private readonly string $siteUrl,
        private readonly string $key,
        private readonly string $translations,
    ) {
    }

    /** @param array{id: int, username: string, email: string, locale: string} $member */
    public function compose(string $subject, string $body, array $member): MailMessage
    {
        $text = $this->texts($member['locale']);
        $url = $this->unsubscribeUrl($member['id']);
        $content = str_replace('{username}', self::e($member['username']), $this->absolute(
            BbcodeRenderer::localize($this->renderer->render($body), $text['spoiler']),
        ));
        $html = '<!doctype html><html><body style="margin:0;padding:24px;font:16px/1.5 sans-serif;color:#1b2420">'
            . '<div style="max-width:600px;margin:0 auto">' . $content
            . '<hr style="border:0;border-top:1px solid #ccc;margin:24px 0">'
            . '<p style="font-size:13px;color:#5a665f">' . self::e($text['why']) . ' <a href="' . self::e($url) . '">'
            . self::e($text['link']) . '</a></p></div></body></html>';
        $plain = html_entity_decode(strip_tags((string) preg_replace(
            ['~<br ?/?>~i', '~<a href="([^"]+)"[^>]*>(.*?)</a>~is', '~</(p|li|tr|blockquote|pre|div)>~i'],
            ["\n", '$2 ($1)', "\n"],
            $content,
        )), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return new MailMessage(
            $member['email'],
            (string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', str_replace('{username}', $member['username'], $subject)),
            trim($plain) . "\n\n--\n" . $text['why'] . "\n" . $text['link'] . ': ' . $url . "\n",
            $html,
            $url,
        );
    }

    public function unsubscribeUrl(int $user): string
    {
        return rtrim($this->siteUrl, '/') . UnsubscribeHandler::PATH . '?u=' . $user . '&t='
            . self::token($this->key, $user);
    }

    public static function token(string $key, int $user): string
    {
        return hash_hmac('sha256', 'unsubscribe:' . $user, $key);
    }

    /** Pictures and links to this site need a full address in a mail. */
    private function absolute(string $html): string
    {
        $parts = parse_url($this->siteUrl);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return (string) preg_replace_callback(
            '~\b(src|href)="/(?!/)~',
            static fn(array $match): string => $match[1] . '="' . self::e($origin) . '/',
            $html,
        );
    }

    /** @return array{why: string, link: string, spoiler: string} */
    private function texts(string $locale): array
    {
        $file = $this->translations . '/' . (str_starts_with($locale, 'tr') ? 'tr' : 'en') . '.json';
        $data = json_decode((string) file_get_contents($file), true, 4, JSON_THROW_ON_ERROR);

        return ['why' => $data['nolviko.newsletter.mail_why'], 'link' => $data['nolviko.newsletter.mail_unsubscribe'],
            'spoiler' => $data['nolviko.newsletter.mail_spoiler']];
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
