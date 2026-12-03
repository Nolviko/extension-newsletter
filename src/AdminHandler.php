<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use Closure;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Mail\MailDeliveryFailed;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\SafeHtml;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminNavigation;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;
use Nolviko\Modules\Seo\Domain\SiteUrl;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;
use Throwable;

/**
 * The mailings page (2026-12-03). Administrators only, with a password confirmation from the last 15 minutes; every
 * save is audited.
 */
final class AdminHandler implements RouteHandler
{
    public const ROUTE = 'nolviko.newsletter.admin';

    private const STATUS = ['draft' => 'status_draft', 'sending' => 'status_sending', 'paused' => 'status_paused',
        'done' => 'status_done', 'cancelled' => 'status_cancelled'];

    private const NOTES = ['not_configured' => 'note_not_configured', 'failing' => 'note_failing'];

    private const ERRORS = ['invalid' => 'error_invalid', 'started' => 'error_started', 'limit' => 'error_limit',
        'no_site' => 'error_no_site', 'confirm' => 'error_confirm', 'mail' => 'error_mail'];

    private const FLASH = '_nolviko_newsletter_notice';

    /** The draft this request has saved, so a later error does not save it a second time. */
    private ?string $saved = null;

    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly AdminSession $admin,
        private readonly CsrfTokens $csrf,
        private readonly Router $router,
        private readonly Session $session,
        private readonly DbalAdminAudit $audit,
        private readonly ErrorResponder $errors,
        private readonly Settings $settings,
        private readonly Closure $campaigns,
        private readonly Closure $mailer,
        private readonly BbcodeRenderer $renderer,
        private readonly SiteUrl $site,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        if ($subject->userId === null || !$subject->allows('admin.access')) {
            return $subject->userId === null
                ? InstallerPage::redirect($this->router->generate(CoreRoutes::LOGIN)) : $this->errors->denied();
        }

        $error = null;
        $input = $request->request->all();
        if ($request->isMethod('POST')) {
            if (!$this->admin->isFresh()) {
                $error = $this->text('reauth');
            } else {
                try {
                    [$action, $id] = $this->act($input, (int) $subject->userId);
                    $this->audit->record((int) $subject->userId, 'nolviko.newsletter.' . $action);
                    $this->session->set(self::FLASH, $this->text($action === 'test' ? 'tested' : 'saved'));

                    return InstallerPage::redirect($this->router->generate(self::ROUTE)
                        . (in_array($action, ['save', 'test'], true) ? '?id=' . $id : ''));
                } catch (Throwable $failure) {
                    $error = $this->text(self::ERRORS[$failure->getMessage()] ?? 'error_failed');
                }
            }
        }
        $id = $error === null ? ($request->query->all()['id'] ?? null) : ($this->saved ?? $input['id'] ?? null);
        $campaign = is_string($id) ? ($this->campaigns)()->find($id) : null;
        if ($error !== null && is_string($input['subject'] ?? null) && is_string($input['body'] ?? null)) {
            $campaign = ['id' => $campaign['id'] ?? '', 'subject' => $input['subject'], 'body' => $input['body'],
                'groups' => self::groups($input), 'status' => $campaign['status'] ?? 'draft'];
        }

        $notice = $this->session->get(self::FLASH);
        $this->session->remove(self::FLASH);
        $html = $this->views->render('extensions/admin_page.twig', [
            'title' => $this->text('title'),
            'nav' => AdminNavigation::items($this->router, $this->translator, CoreRoutes::ADMIN_EXTENSIONS),
            'body' => new SafeHtml($this->body($campaign, is_string($notice) ? $notice : null, $error)),
        ]);

        return new Response($html, $error === null ? 200 : 422, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: string} What was done and the mailing's ID.
     */
    private function act(array $input, int $actor): array
    {
        $action = is_string($input['do'] ?? null) ? $input['do'] : '';
        $id = is_string($input['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $input['id']) === 1
            ? $input['id'] : null;
        $campaigns = ($this->campaigns)();
        if ($action === 'limit') {
            $this->settings->saveLimit(is_string($input['limit'] ?? null) ? (int) $input['limit'] : 0);

            return ['limit', ''];
        }
        if (in_array($action, ['save', 'test', 'send'], true)) {
            $id = $campaigns->save(
                $id,
                is_string($input['subject'] ?? null) ? $input['subject'] : '',
                is_string($input['body'] ?? null) ? $input['body'] : '',
                self::groups($input),
            );
            $this->saved = $id;
            if ($action !== 'save' && !$this->site->configured()) {
                throw new RuntimeException('no_site');
            }
            if ($action === 'test') {
                $this->test($id, $actor);
            }
            if ($action === 'send') {
                if (($input['confirm'] ?? null) !== '1') {
                    throw new RuntimeException('confirm');
                }
                $this->settings->key();
                $campaigns->move($id, 'sending') || throw new RuntimeException('started');
            }

            return [$action, $id];
        }
        if ($id === null) {
            throw new RuntimeException('failed');
        }
        match ($action) {
            'pause' => $campaigns->move($id, 'paused') || throw new RuntimeException('failed'),
            'resume' => $campaigns->move($id, 'sending') || throw new RuntimeException('failed'),
            'cancel' => $campaigns->move($id, 'cancelled') || throw new RuntimeException('failed'),
            'delete' => $campaigns->delete($id),
            default => throw new RuntimeException('failed'),
        };

        return [$action, $id];
    }

    private function test(string $id, int $actor): void
    {
        $campaign = ($this->campaigns)()->find($id) ?? throw new RuntimeException('failed');
        $member = ($this->campaigns)()->member($actor) ?? throw new RuntimeException('failed');
        $letter = new Letter(
            $this->renderer,
            (string) $this->site->absolute($this->site->basePath() . '/'),
            $this->settings->key(),
            dirname(__DIR__) . '/translations',
        );
        $message = $letter->compose($campaign['subject'], $campaign['body'], ['id' => $actor] + $member);
        try {
            ($this->mailer)()->send($message);
        } catch (MailDeliveryFailed) {
            throw new RuntimeException('mail');
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return list<int>
     */
    private static function groups(array $input): array
    {
        $groups = [];
        foreach (is_array($input['groups'] ?? null) ? $input['groups'] : [] as $group) {
            if (is_string($group) && preg_match('/^[1-9][0-9]{0,17}$/D', $group) === 1) {
                $groups[(int) $group] = (int) $group;
            }
        }

        return array_slice(array_values($groups), 0, 100);
    }

    /** @param array<string, mixed>|null $campaign */
    private function body(?array $campaign, ?string $notice, ?string $error): string
    {
        $fresh = $this->admin->isFresh();
        $html = ($notice === null ? '' : '<p role="status">' . $this->e($notice) . '</p>')
            . ($error === null ? '' : '<p role="alert">' . $this->e($error) . '</p>')
            . ($fresh ? '' : '<p>' . $this->e($this->text('reauth')) . ' <a href="'
                . $this->e($this->router->generate(CoreRoutes::ADMIN_REAUTH)) . '">'
                . $this->e($this->translator->translate('admin.reauth.title')) . '</a></p>')
            . '<p class="meta">' . $this->e($this->text('help')) . '</p>';

        return $html . (($campaign['status'] ?? 'draft') === 'draft' ? $this->editor($campaign, $fresh)
            : $this->preview($campaign)) . $this->list($fresh) . $this->limit($fresh);
    }

    /** @param array<string, mixed>|null $campaign */
    private function editor(?array $campaign, bool $fresh): string
    {
        $chosen = $campaign['groups'] ?? [];
        $groups = '';
        foreach (($this->campaigns)()->groups() as $group) {
            $groups .= '<option value="' . $group['id'] . '"' . (in_array($group['id'], $chosen, true)
                ? ' selected' : '') . '>' . $this->e($group['name']) . '</option>';
        }
        $off = $fresh ? '' : ' disabled';

        return '<form method="post" action="' . $this->e($this->router->generate(self::ROUTE))
            . '" class="panel panel-pad stack">' . $this->hidden((string) ($campaign['id'] ?? ''))
            . '<p><label for="f-subject">' . $this->e($this->text('field_subject')) . '</label><input id="f-subject" '
            . 'type="text" name="subject" maxlength="150" required value="' . $this->e($campaign['subject'] ?? '')
            . '"></p><p><label for="f-body">' . $this->e($this->text('field_body')) . '</label><textarea id="f-body" '
            . 'name="body" rows="14" maxlength="60000" required>' . $this->e($campaign['body'] ?? '') . '</textarea>'
            . '<span class="hint">' . $this->e($this->text('hint_body')) . '</span></p><p><label for="f-groups">'
            . $this->e($this->text('field_groups')) . '</label><select id="f-groups" name="groups[]" multiple size="6">'
            . $groups . '</select><span class="hint">' . $this->e($this->text('hint_groups')) . '</span></p>'
            . ($campaign === null ? '' : '<p>' . $this->e($this->translator->translate(
                'nolviko.newsletter.recipients',
                ['count' => ($this->campaigns)()->count($chosen)],
            )) . '</p>')
            . '<p><button type="submit" name="do" value="save"' . $off . '>' . $this->e($this->text('do_save'))
            . '</button> <button type="submit" name="do" value="test"' . $off . '>' . $this->e($this->text('do_test'))
            . '</button></p><p><label><input type="checkbox" name="confirm" value="1"> '
            . $this->e($this->text('confirm')) . '</label></p><p><button type="submit" name="do" value="send"' . $off
            . '>' . $this->e($this->text('do_send')) . '</button></p></form>';
    }

    /** @param array<string, mixed> $campaign */
    private function preview(array $campaign): string
    {
        return '<section class="panel panel-pad stack"><h2><bdi>' . $this->e($campaign['subject']) . '</bdi></h2><div>'
            . BbcodeRenderer::localize($this->renderer->render($campaign['body']), $this->text('mail_spoiler'))
            . '</div><p><a href="' . $this->e($this->router->generate(self::ROUTE)) . '">'
            . $this->e($this->text('new')) . '</a></p></section>';
    }

    private function list(bool $fresh): string
    {
        $rows = '';
        foreach (($this->campaigns)()->all() as $row) {
            $actions = match ($row['status']) {
                'sending' => ['pause', 'cancel'],
                'paused' => ['resume', 'cancel'],
                default => ['delete'],
            };
            $buttons = '';
            foreach ($actions as $action) {
                $buttons .= '<button class="btn-s" type="submit" name="do" value="' . $action . '"'
                    . ($fresh ? '' : ' disabled') . '>' . $this->e($this->text(match ($action) {
                        'pause' => 'do_pause',
                        'resume' => 'do_resume',
                        'cancel' => 'do_cancel',
                        default => 'do_delete',
                    })) . '</button> ';
            }
            $note = self::NOTES[$row['note']] ?? null;
            $rows .= '<tr><td><a href="' . $this->e($this->router->generate(self::ROUTE)) . '?id=' . $row['id']
                . '"><bdi>' . $this->e($row['subject']) . '</bdi></a></td><td>'
                . $this->e($this->text(self::STATUS[$row['status']] ?? 'status_draft'))
                . ($note === null ? '' : '<br><span class="meta">' . $this->e($this->text($note)) . '</span>')
                . '</td><td>' . $row['sent'] . ' / ' . $row['total'] . '</td><td>' . $row['failed']
                . '</td><td><form method="post" action="' . $this->e($this->router->generate(self::ROUTE)) . '">'
                . $this->hidden((string) $row['id']) . $buttons . '</form></td></tr>';
        }
        if ($rows === '') {
            return '';
        }
        $head = '';
        foreach (['col_subject', 'col_status', 'col_sent', 'col_failed', 'col_actions'] as $column) {
            $head .= '<th scope="col">' . $this->e($this->text($column)) . '</th>';
        }

        return '<h2>' . $this->e($this->text('list')) . '</h2><div class="table-wrap"><table><thead><tr>' . $head
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    private function limit(bool $fresh): string
    {
        return '<form method="post" action="' . $this->e($this->router->generate(self::ROUTE))
            . '" class="panel panel-pad stack">' . $this->hidden('') . '<p><label for="f-limit">'
            . $this->e($this->text('field_limit')) . '</label><input id="f-limit" type="number" name="limit" min="10" '
            . 'max="10000" value="' . $this->settings->limit() . '"><span class="hint">'
            . $this->e($this->text('hint_limit')) . '</span></p><p><button type="submit" name="do" value="limit"'
            . ($fresh ? '' : ' disabled') . '>' . $this->e($this->text('save')) . '</button></p></form>';
    }

    private function hidden(string $id): string
    {
        return '<input type="hidden" name="' . $this->e(CsrfTokens::FIELD) . '" value="'
            . $this->e($this->csrf->token()) . '"><input type="hidden" name="id" value="' . $this->e($id) . '">';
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
