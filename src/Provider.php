<?php

declare(strict_types=1);

/*
 * Nolviko Newsletter extension (2026-12-03, PLG-13): mail to members or groups, sent by background runs within an
 * hourly limit, with an unsubscribe link in every mail (extension API 1.5.0, task()).
 */

use Doctrine\DBAL\Connection;
use NolvikoExt\Newsletter\AdminHandler;
use NolvikoExt\Newsletter\Campaigns;
use NolvikoExt\Newsletter\Letter;
use NolvikoExt\Newsletter\Sender;
use NolvikoExt\Newsletter\Settings;
use NolvikoExt\Newsletter\UnsubscribeHandler;
use Nolviko\Core\Container\Lazy;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionProvider;
use Nolviko\Core\Extensions\ExtensionTask;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Mail\Mailer;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;
use Nolviko\Modules\Permissions\Domain\PermissionType;
use Nolviko\Modules\Seo\Domain\SiteUrl;
use Nolviko\Modules\Users\Http\RequestSubject;

require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Campaigns.php';
require_once __DIR__ . '/UnsubscribeHandler.php';
require_once __DIR__ . '/Letter.php';
require_once __DIR__ . '/Sender.php';
require_once __DIR__ . '/AdminHandler.php';

return new class implements ExtensionProvider {
    public function register(ExtensionContext $context): void
    {
        $directory = $context->storage();
        $tables = [$context->table('campaigns'), $context->table('optouts')];
        $context->service(
            'nolviko.newsletter.campaigns',
            static fn(Connection $db): Campaigns => new Campaigns($db, ...$tables),
            [Connection::class],
        );
        $context->task(static function (ExtensionTask $task) use ($directory, $tables): void {
            $campaigns = new Campaigns($task->db, ...$tables);
            if ($task->siteUrl === '' || $campaigns->sending() === null) {
                return;
            }
            $settings = new Settings($directory);
            $letter = new Letter(
                new BbcodeRenderer(),
                $task->siteUrl,
                $settings->key(),
                dirname(__DIR__) . '/translations',
            );
            (new Sender($campaigns, $letter, $task->mailer, $settings->limit(), $task->deadline))->run(time());
        });
        $context->permission(
            new PermissionDefinition('nolviko.newsletter.unsubscribe', PermissionType::Bool, default: true),
        );
        $context->route(
            new RouteDefinition(UnsubscribeHandler::ROUTE, UnsubscribeHandler::PATH, ['GET', 'POST']),
            'nolviko.newsletter.unsubscribe',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                CsrfTokens $csrf,
                ErrorResponder $errors,
                Closure $campaigns,
            ): UnsubscribeHandler => new UnsubscribeHandler(
                $translator,
                $views,
                $csrf,
                $errors,
                new Settings($directory),
                $campaigns,
            ),
            [MessageTranslator::class, TemplateRenderer::class, CsrfTokens::class, ErrorResponder::class,
                new Lazy('nolviko.newsletter.campaigns')],
        );
        $context->permission(
            new PermissionDefinition('nolviko.newsletter.manage', PermissionType::Bool, default: true),
        );
        $context->route(
            new RouteDefinition(
                AdminHandler::ROUTE,
                '/ext/nolviko/newsletter/admin',
                ['GET', 'POST'],
                requiresHttps: true,
            ),
            'nolviko.newsletter.manage',
            static fn(
                MessageTranslator $translator,
                TemplateRenderer $views,
                RequestSubject $subjects,
                AdminSession $admin,
                CsrfTokens $csrf,
                Router $router,
                Session $session,
                Connection $db,
                ErrorResponder $errors,
                Closure $campaigns,
                Closure $mailer,
                BbcodeRenderer $renderer,
                SiteUrl $site,
            ): AdminHandler => new AdminHandler(
                $translator,
                $views,
                $subjects,
                $admin,
                $csrf,
                $router,
                $session,
                new DbalAdminAudit($db),
                $errors,
                new Settings($directory),
                $campaigns,
                $mailer,
                $renderer,
                $site,
            ),
            [
                MessageTranslator::class, TemplateRenderer::class, RequestSubject::class, AdminSession::class,
                CsrfTokens::class, Router::class, Session::class, Connection::class, ErrorResponder::class,
                new Lazy('nolviko.newsletter.campaigns'), new Lazy(Mailer::class), BbcodeRenderer::class,
                SiteUrl::class,
            ],
        );
        $context->adminPage(AdminHandler::ROUTE);
    }
};
