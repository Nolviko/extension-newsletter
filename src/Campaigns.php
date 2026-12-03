<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * The mailings and who gets them: active, not banned members who did not turn mailings off, either in their account
 * (group mail) or with an unsubscribe link. A mailing walks the member IDs upwards (cursor_id).
 */
final class Campaigns
{
    public const MAX = 200;

    /** Status => statuses it may be reached from. */
    private const MOVES = ['sending' => ['draft', 'paused'], 'paused' => ['sending'],
        'cancelled' => ['draft', 'sending', 'paused']];

    public function __construct(
        private readonly Connection $db,
        private readonly string $campaigns,
        private readonly string $optouts,
    ) {
    }

    /** @return list<array<string, mixed>> Newest first. */
    public function all(): array
    {
        return array_map(self::row(...), $this->db->fetchAllAssociative(
            'SELECT * FROM ' . $this->campaigns . ' ORDER BY created_at DESC, id DESC LIMIT ' . self::MAX,
        ));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM ' . $this->campaigns . ' WHERE id = ?', [$id]);

        return $row === false ? null : self::row($row);
    }

    /** @return array<string, mixed>|null The oldest mailing that is being sent. */
    public function sending(): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM ' . $this->campaigns . " WHERE status = 'sending' ORDER BY created_at, id LIMIT 1",
        );

        return $row === false ? null : self::row($row);
    }

    /**
     * Saves a draft and returns its ID; a mailing that has started can no longer be changed.
     *
     * @param list<int> $groups Empty: every member.
     */
    public function save(?string $id, string $subject, string $body, array $groups): string
    {
        $subject = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', mb_scrub($subject)));
        $body = trim(mb_scrub($body));
        if ($subject === '' || $body === '' || mb_strlen($subject) > 150 || strlen($body) > 60000) {
            throw new RuntimeException('invalid');
        }
        $data = ['subject' => $subject, 'body' => $body, 'audience' => json_encode($groups, JSON_THROW_ON_ERROR)];
        if ($id !== null) {
            $changed = $this->db->fetchOne(
                'SELECT COUNT(*) FROM ' . $this->campaigns . " WHERE id = ? AND status = 'draft'",
                [$id],
            );
            if ((int) $changed !== 1) {
                throw new RuntimeException('started');
            }
            $this->db->update($this->campaigns, $data, ['id' => $id, 'status' => 'draft']);

            return $id;
        }
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM ' . $this->campaigns) >= self::MAX) {
            throw new RuntimeException('limit');
        }
        $id = bin2hex(random_bytes(16));
        $this->db->insert($this->campaigns, $data + ['id' => $id, 'status' => 'draft', 'cursor_id' => 0, 'total' => 0,
            'sent' => 0, 'failed' => 0, 'streak' => 0, 'note' => '', 'hour_at' => 0, 'hour_sent' => 0,
            'created_at' => time()]);

        return $id;
    }

    public function move(string $id, string $status): bool
    {
        $campaign = $this->find($id);
        if ($campaign === null || !in_array($campaign['status'], self::MOVES[$status] ?? [], true)) {
            return false;
        }
        $data = ['status' => $status, 'note' => '', 'streak' => 0];
        if ($campaign['status'] === 'draft' && $status === 'sending') {
            $data['total'] = $this->count($campaign['groups']);
        }

        return $this->db->update($this->campaigns, $data, ['id' => $id, 'status' => $campaign['status']]) === 1;
    }

    public function delete(string $id): void
    {
        $this->db->executeStatement(
            'DELETE FROM ' . $this->campaigns . " WHERE id = ? AND status IN ('draft', 'done', 'cancelled')",
            [$id],
        );
    }

    /** @param list<int> $groups */
    public function count(array $groups): int
    {
        [$where, $parameters, $types] = $this->audience($groups);

        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM users u ' . $where, $parameters, $types);
    }

    /**
     * @param list<int> $groups
     * @return list<array{id: int, username: string, email: string, locale: string}>
     */
    public function recipients(array $groups, int $after, int $limit): array
    {
        [$where, $parameters, $types] = $this->audience($groups);
        $rows = $this->db->fetchAllAssociative(
            'SELECT u.id, u.username, u.email, u.preferred_locale FROM users u ' . $where
                . ' AND u.id > ? ORDER BY u.id LIMIT ' . $limit,
            [...$parameters, $after],
            $types,
        );

        return array_map(static fn(array $row): array => ['id' => (int) $row['id'],
            'username' => (string) $row['username'], 'email' => (string) $row['email'],
            'locale' => (string) $row['preferred_locale']], $rows);
    }

    /**
     * Takes one recipient before the mail is sent, so a crash or a second run never sends it twice (a crash in
     * between leaves that one member out).
     *
     * @param array<string, mixed> $campaign
     */
    public function claim(array $campaign, int $user, int $hour): bool
    {
        $same = $campaign['hour_at'] === $hour;

        return $this->db->update(
            $this->campaigns,
            ['cursor_id' => $user, 'hour_at' => $hour, 'hour_sent' => $same ? $campaign['hour_sent'] + 1 : 1],
            ['id' => $campaign['id'], 'cursor_id' => $campaign['cursor_id'], 'status' => 'sending'],
        ) === 1;
    }

    /** Mail handed over by every mailing in this clock hour. */
    public function sentInHour(int $hour): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COALESCE(SUM(hour_sent), 0) FROM ' . $this->campaigns . ' WHERE hour_at = ?',
            [$hour],
        );
    }

    public function result(string $id, bool $sent): int
    {
        $this->db->executeStatement('UPDATE ' . $this->campaigns . ' SET ' . ($sent
            ? 'sent = sent + 1, streak = 0' : 'failed = failed + 1, streak = streak + 1') . ' WHERE id = ?', [$id]);

        return (int) $this->db->fetchOne('SELECT streak FROM ' . $this->campaigns . ' WHERE id = ?', [$id]);
    }

    public function finish(string $id, int $cursor): void
    {
        $this->db->update(
            $this->campaigns,
            ['status' => 'done'],
            ['id' => $id, 'status' => 'sending', 'cursor_id' => $cursor],
        );
    }

    public function pause(string $id, string $note): void
    {
        $this->db->update($this->campaigns, ['status' => 'paused', 'note' => $note], ['id' => $id,
            'status' => 'sending']);
    }

    public function optedOut(int $user): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM ' . $this->optouts . ' WHERE user_id = ?', [$user]) !== false;
    }

    public function optOut(int $user): void
    {
        if (!$this->optedOut($user)) {
            $this->db->insert($this->optouts, ['user_id' => $user, 'created_at' => time()]);
        }
    }

    public function optIn(int $user): void
    {
        $this->db->delete($this->optouts, ['user_id' => $user]);
    }

    /** @return list<array{id: int, name: string}> */
    public function groups(): array
    {
        return array_map(
            static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $this->db->fetchAllAssociative('SELECT id, name FROM usergroups WHERE id <> 1 ORDER BY name, id'),
        );
    }

    /** @return array{username: string, email: string, locale: string}|null */
    public function member(int $user): ?array
    {
        $row = $this->db->fetchAssociative('SELECT username, email, preferred_locale FROM users WHERE id = ?', [$user]);

        return $row === false ? null : ['username' => (string) $row['username'], 'email' => (string) $row['email'],
            'locale' => (string) $row['preferred_locale']];
    }

    /**
     * @param list<int> $groups
     * @return array{0: string, 1: list<mixed>, 2: array<int, mixed>}
     */
    private function audience(array $groups): array
    {
        $where = "LEFT JOIN member_options o ON o.user_id = u.id WHERE u.status = 'active' AND u.email <> '' "
            . 'AND COALESCE(o.group_mail, 1) = 1 AND NOT EXISTS (SELECT 1 FROM ' . $this->optouts
            . ' x WHERE x.user_id = u.id) AND NOT EXISTS (SELECT 1 FROM user_bans b WHERE b.user_id = u.id '
            . 'AND b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > ?))';
        $parameters = [gmdate('Y-m-d H:i:s.000000')];
        if ($groups === []) {
            return [$where, $parameters, []];
        }

        return [$where . ' AND EXISTS (SELECT 1 FROM usergroup_members m WHERE m.user_id = u.id '
            . 'AND m.usergroup_id IN (?))', [...$parameters, $groups], [1 => ArrayParameterType::INTEGER]];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $row): array
    {
        $groups = json_decode((string) $row['audience'], true);
        foreach (['cursor_id', 'total', 'sent', 'failed', 'streak', 'hour_at', 'hour_sent', 'created_at'] as $name) {
            $row[$name] = (int) $row[$name];
        }

        return ['groups' => array_values(array_filter(is_array($groups) ? $groups : [], 'is_int'))] + $row;
    }
}
