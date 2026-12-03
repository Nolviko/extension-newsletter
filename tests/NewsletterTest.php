<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nolviko\Core\Mail\MailDeliveryFailed;
use Nolviko\Core\Mail\Mailer;
use Nolviko\Core\Mail\MailMessage;
use Nolviko\Modules\Editor\Domain\BbcodeRenderer;
use NolvikoExt\Newsletter\Campaigns;
use NolvikoExt\Newsletter\Letter;
use NolvikoExt\Newsletter\Sender;
use PHPUnit\Framework\TestCase;

final class NewsletterTest extends TestCase
{
    private Connection $db;

    private Campaigns $campaigns;

    private Letter $letter;

    protected function setUp(): void
    {
        foreach (['Settings', 'Campaigns', 'UnsubscribeHandler', 'Letter', 'Sender'] as $file) {
            require_once dirname(__DIR__) . '/src/' . $file . '.php';
        }
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'CREATE TABLE users (id INTEGER, username TEXT, email TEXT, status TEXT, preferred_locale TEXT)',
                'CREATE TABLE member_options (user_id INTEGER, group_mail INTEGER)',
                'CREATE TABLE user_bans (user_id INTEGER, lifted_at TEXT, expires_at TEXT)',
                'CREATE TABLE usergroup_members (user_id INTEGER, usergroup_id INTEGER)',
                'CREATE TABLE c (id TEXT, subject TEXT, body TEXT, audience TEXT, status TEXT, cursor_id INTEGER, '
                    . 'total INTEGER, sent INTEGER, failed INTEGER, streak INTEGER, note TEXT, hour_at INTEGER, '
                    . 'hour_sent INTEGER, created_at INTEGER)',
                'CREATE TABLE o (user_id INTEGER, created_at INTEGER)',
            ] as $sql
        ) {
            $this->db->executeStatement($sql);
        }
        for ($id = 1; $id <= 30; ++$id) {
            $this->db->insert('users', ['id' => $id, 'username' => 'u<' . $id, 'email' => $id . '@example.test',
                'status' => $id === 2 ? 'pending' : 'active', 'preferred_locale' => $id === 1 ? 'tr' : null]);
            $this->db->insert('usergroup_members', ['user_id' => $id, 'usergroup_id' => $id % 2 === 0 ? 4 : 5]);
        }
        $this->db->insert('member_options', ['user_id' => 3, 'group_mail' => 0]);
        $this->db->insert('user_bans', ['user_id' => 4, 'lifted_at' => null, 'expires_at' => null]);
        $this->campaigns = new Campaigns($this->db, 'c', 'o');
        $this->letter = new Letter(
            new BbcodeRenderer(),
            'https://site.test/forum',
            str_repeat('a', 64),
            dirname(__DIR__) . '/translations',
        );
        $this->campaigns->optOut(5);
        $this->campaigns->optOut(5);
    }

    public function testOnlyMembersWhoWantItGetItOnceAndWithinTheHourlyLimit(): void
    {
        $mailer = new class implements Mailer {
            /** @var list<string> */
            public array $to = [];

            public function send(MailMessage $message): void
            {
                $this->to[] = $message->to;
            }
        };
        $id = $this->campaigns->save(null, 'Hi', 'Text', []);
        self::assertTrue($this->campaigns->move($id, 'sending'));
        self::assertSame(26, $this->campaigns->find($id)['total']);

        self::assertSame(10, $this->sender($mailer, 15)->run(7200));
        self::assertSame(5, $this->sender($mailer, 15)->run(7201));
        self::assertSame(0, $this->sender($mailer, 15)->run(7202));
        self::assertSame(10, $this->sender($mailer, 15)->run(10800));
        self::assertSame(1, $this->sender($mailer, 15)->run(10801));
        $this->sender($mailer, 15)->run(14400);

        self::assertSame('done', $this->campaigns->find($id)['status']);
        self::assertSame(26, $this->campaigns->find($id)['sent']);
        self::assertCount(26, array_unique($mailer->to));
        foreach ([2, 3, 4, 5] as $left) {
            self::assertNotContains($left . '@example.test', $mailer->to);
        }
        self::assertSame(13, $this->campaigns->count([4]));
    }

    public function testAnotherRunThatMovedOnFirstIsNotSentAgain(): void
    {
        $id = $this->campaigns->save(null, 'Hi', 'Text', []);
        $this->campaigns->move($id, 'sending');
        $old = $this->campaigns->find($id);

        self::assertTrue($this->campaigns->claim($old, 1, 2));
        self::assertFalse($this->campaigns->claim($old, 1, 2));
    }

    public function testBrokenMailServerPausesTheMailing(): void
    {
        $mailer = new class implements Mailer {
            public function send(MailMessage $message): void
            {
                throw new MailDeliveryFailed('mail_send_failed');
            }
        };
        $id = $this->campaigns->save(null, 'Hi', 'Text', []);
        $this->campaigns->move($id, 'sending');
        $this->sender($mailer, 100)->run(7200);

        self::assertSame(['paused', 5, 'failing'], array_map(
            fn(string $key): mixed => $this->campaigns->find($id)[$key],
            ['status', 'failed', 'note'],
        ));
        self::assertTrue($this->campaigns->move($id, 'sending'));
        self::assertFalse($this->campaigns->move($id, 'done'));
    }

    public function testLetterEscapesNamesAndCarriesTheSignedLink(): void
    {
        $member = ['id' => 7, 'username' => 'a<b', 'email' => 'a@example.test', 'locale' => 'tr'];
        $mail = $this->letter->compose('Hi {username}', '[b]Dear {username}[/b] <x>', $member);

        self::assertSame('Hi a<b', $mail->subject);
        self::assertStringContainsString('a&lt;b', $mail->html);
        self::assertStringNotContainsString('a<b', $mail->html);
        self::assertStringContainsString('Dear a<b', $mail->text);
        self::assertStringContainsString('Abonelikten', $mail->html);
        $link = 'https://site.test/forum/ext/nolviko/newsletter/unsubscribe?u=7&t=';
        self::assertStringStartsWith($link, (string) $mail->unsubscribeUrl);
        self::assertNotSame(Letter::token('k', 7), Letter::token('k', 8));
    }

    private function sender(Mailer $mailer, int $limit): Sender
    {
        return new Sender($this->campaigns, $this->letter, static fn(): Mailer => $mailer, $limit, PHP_INT_MAX);
    }
}
