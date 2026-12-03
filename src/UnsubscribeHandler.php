<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use Closure;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page behind the link in every mail; the signed link is enough, no sign-in. Opening it changes nothing (mail
 * scanners open links): the member confirms with a button, and can take it back there.
 */
final class UnsubscribeHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.newsletter.unsubscribe';

    public const PATH = '/ext/nolviko/newsletter/unsubscribe';

    /** @param Closure(): Campaigns $campaigns */
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly CsrfTokens $csrf,
        private readonly ErrorResponder $errors,
        private readonly Settings $settings,
        private readonly Closure $campaigns,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $query = $request->query->all();
        $user = $query['u'] ?? null;
        $token = $query['t'] ?? null;
        if (
            !is_string($user) || preg_match('/^[1-9][0-9]{0,17}$/D', $user) !== 1 || !is_string($token)
            || !hash_equals(Letter::token($this->settings->key(), (int) $user), $token)
        ) {
            return $this->errors->notFound();
        }
        $campaigns = ($this->campaigns)();
        if ($request->isMethod('POST')) {
            ($request->request->all()['choice'] ?? null) === 'in' ? $campaigns->optIn((int) $user)
                : $campaigns->optOut((int) $user);
        }
        $out = $campaigns->optedOut((int) $user);
        $html = '<p' . ($request->isMethod('POST') ? ' role="status"' : '') . '>'
            . $this->e($this->text($out ? 'unsubscribed' : 'unsubscribe_ask')) . '</p><form method="post" action="?u='
            . $user . '&amp;t=' . $this->e($token) . '"><input type="hidden" name="' . $this->e(CsrfTokens::FIELD)
            . '" value="' . $this->e($this->csrf->token()) . '"><button type="submit" name="choice" value="'
            . ($out ? 'in' : 'out') . '">' . $this->e($this->text($out ? 'resubscribe' : 'unsubscribe'))
            . '</button></form>';

        return new Response($this->views->render('extensions/page.twig', [
            'title' => $this->text('unsubscribe_title'), 'body' => new SafeHtml($html),
        ]), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer']);
    }

    private function text(string $key): string
    {
        return $this->translator->translate('nolviko.newsletter.' . $key);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
