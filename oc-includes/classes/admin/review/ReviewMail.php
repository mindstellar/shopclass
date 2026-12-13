<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\review;

use mindstellar\container\Container;
use mindstellar\job\JobQueue;
use mindstellar\mail\CoreEmails;
use mindstellar\model\KeyValue;
use mindstellar\security\RateLimit;
use mindstellar\user\role\event\RoleRequested;
use mindstellar\user\role\UserRoles;
use mindstellar\user\UserStore;
use mindstellar\utility\Clock;
use mindstellar\utility\SystemClock;

/**
 * Tells the admins about review items by e-mail: one mail each time, or one summary per hour,
 * as the admin_review_mail setting says. Past the hourly limit of a kind, the rest wait for the summary.
 */
final class ReviewMail
{
    public const EACH   = 'each';
    public const HOURLY = 'hourly';
    public const OFF    = 'off';
    public const JOB    = 'review.summary';

    /** Default of admin_review_mail_max: each-time mails per kind per hour. */
    public const FLOOD = 10;

    /** Highest admin_review_mail_max an admin may save. */
    public const FLOOD_CAP = 1000;

    private const FEED   = 'review_feed';
    private const MAILED = 'review_mailed';

    /** Rows one summary reads, rows it lists, and rows a kind may store per hour. */
    private const READ = 1000;
    private const LIST = 50;
    private const KEEP = 200;

    /** A week of rows covers a site whose cron stopped for a few days; older ones are stale. */
    private const FEED_TTL = 7 * 86400;

    /**
     * Each kind's switch preference and admin page. A generic kind mails the generic template;
     * the others are the old mails, run by core's listener on their own hook.
     */
    private const KINDS = [
        'listing.new'           => ['pref' => 'notify_new_item', 'page' => 'items', 'generic' => false],
        'listing.edited'        => ['pref' => 'notify_new_item', 'page' => 'items', 'generic' => false],
        'comment.new'           => ['pref' => 'notify_new_comment', 'page' => 'comments', 'generic' => false],
        'user.new'              => ['pref' => 'notify_new_user', 'page' => 'users', 'generic' => false],
        'listing.flagged'       => ['pref' => 'notify_review_listings', 'page' => 'items', 'generic' => true],
        'listing.reported'      => ['pref' => 'notify_review_listings', 'page' => 'items', 'generic' => true],
        'message.held'          => ['pref' => 'notify_review_messages', 'page' => 'messages', 'generic' => true],
        'conversation.reported' => ['pref' => 'notify_review_messages', 'page' => 'messages', 'generic' => true],
    ];

    private static ?self $instance = null;

    public function __construct(
        private Clock $clock = new SystemClock(),
        private KeyValue $store = new KeyValue()
    ) {
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public static function registerJobs(): void
    {
        osc_job_register_handler(self::JOB, static function (): void {
            self::getInstance()->summary();
        });
        osc_job_describe(self::JOB, __('Admin review summary e-mail'));
    }

    /** The admin page a kind is dealt on, as ModeratorAccess::pages() names it. */
    public static function page(string $kind): string
    {
        return self::spec($kind)['page'] ?? '';
    }

    /** Whether only full admins get the kind's mails. */
    public static function adminsOnly(string $kind): bool
    {
        return self::spec($kind)['adminsOnly'] ?? false;
    }

    /**
     * A user asked for a role: mail the admins "name asks for the role". The note stays out of the mail.
     */
    public static function onRoleRequested(RoleRequested $event): void
    {
        self::getInstance()->notifyGeneric('role.request', crc32($event->userId() . ':' . $event->roleId()), static function () use ($event): array {
            $user = UserStore::find($event->userId());
            $role = Container::root()->get(UserRoles::class)->get($event->roleId());

            return [
                'text' => sprintf(__('%1$s asks for the role %2$s'), (string) ($user['s_name'] ?? ''), $role === null ? $event->roleId() : $role->label()),
                'path' => '?page=users&requests=1',
            ];
        });
    }

    /**
     * Where a kind's mail switch is and how it is shown: core's fixed kinds first, then the kinds on the
     * review queue. Null for a kind nobody registered.
     *
     * @return array{pref:?array{0:string,1:string},page:string,generic:bool,adminsOnly:bool}|null
     */
    private static function spec(string $kind): ?array
    {
        if (isset(self::KINDS[$kind])) {
            $spec = self::KINDS[$kind];

            return ['pref' => ['osclass', $spec['pref']], 'page' => $spec['page'], 'generic' => $spec['generic'], 'adminsOnly' => false];
        }
        try {
            $found = ReviewQueue::getInstance()->kind($kind);
        } catch (\Throwable $e) {
            self::log($kind . ' not looked up', $e);

            return null;
        }

        return $found === null ? null : ['pref' => $found->mailPref, 'page' => $found->page, 'generic' => true, 'adminsOnly' => $found->adminsOnly];
    }

    /**
     * A report, keyword hit or held message: mail the generic template now, or keep a row for
     * the summary. $describe runs only when one is written. Never throws.
     *
     * @param \Closure():array{text:string,path:string} $describe path is the admin URL part, such as `?page=items`
     */
    public function notifyGeneric(string $kind, int $subjectId, \Closure $describe): void
    {
        if (!$this->wanted($kind, true)) {
            return;
        }
        $now = $this->clock->now();
        $key = $kind . ':' . $subjectId;
        try {
            // One mail per subject a day, so many reports of one listing are one mail.
            if (!$this->store->claim(self::MAILED, $key, $now + 86400, 'sent', null, $now)) {
                return;
            }
        } catch (\Throwable $e) {
            self::log($kind . ' not sent', $e);

            return;
        }
        try {
            if (!$this->direct($kind, $now)) {
                $this->feed($kind, $key, $describe, $now);
            } elseif (!CoreEmails::adminReview(self::label($kind), self::note($describe()), self::adminsOnly($kind) ? ReviewRecipients::ADMINS_ONLY : self::page($kind))) {
                throw new \RuntimeException('the mail failed');
            }
        } catch (\Throwable $e) {
            // Unclaim, so the next report of this subject tries again.
            try {
                $this->store->delete(self::MAILED, $key);
            } catch (\Throwable) {
            }
            self::log($kind . ' not sent', $e);
        }
    }

    /**
     * A new listing, edited listing, comment or user: core's listener on the old hook calls this,
     * so the hook still runs for plugins in every mode. $send is core's own mail and runs now, or a
     * row waits for the summary; its errors are not caught.
     *
     * @param \Closure():array{text:string,path:string} $describe as for notifyGeneric()
     * @param \Closure():void                           $send
     */
    public function notifyLegacy(string $kind, int $subjectId, \Closure $describe, \Closure $send): void
    {
        if (!$this->wanted($kind, false)) {
            return;
        }
        $now = $this->clock->now();
        try {
            if (!$this->direct($kind, $now)) {
                $this->feed($kind, $kind . ':' . $subjectId, $describe, $now);

                return;
            }
        } catch (\Throwable $e) {
            // A row that cannot be kept is better sent now.
            self::log($kind . ' not kept for the summary', $e);
        }
        $send();
    }

    /**
     * The review.summary job: mail what the feed holds, once to the administrators and once to
     * the moderators, then drop the rows it mailed. Rows it could not mail wait for the next run.
     */
    public function summary(): void
    {
        if (self::mode() === self::OFF) {
            $this->store->deleteGroup(self::FEED);

            return;
        }
        $start = $this->clock->now();
        $rows  = [];
        foreach ($this->store->group(self::FEED, self::READ) as $key => $row) {
            $data = json_decode((string) $row['value'], true);
            $kind = is_array($data) ? (string) ($data['kind'] ?? '') : '';
            // A row from after the run started may hold a change this run did not read.
            $spec = self::spec($kind);
            if ($spec !== null && (int) ($data['at'] ?? 0) > $start) {
                continue;
            }
            if ($spec === null || $spec['pref'] === null || !self::prefOn($spec['pref'])) {
                $this->store->delete(self::FEED, (string) $key, null, (string) $row['value']);
                continue;
            }
            $path   = (string) ($data['path'] ?? '');
            $rows[] = ['key' => (string) $key, 'value' => (string) $row['value'], 'kind' => $kind,
                'text' => (string) ($data['text'] ?? ''), 'path' => str_starts_with($path, '?') ? $path : '', 'at' => (int) $data['at']];
        }
        if ($rows !== []) {
            usort($rows, static fn (array $a, array $b): int => [$b['at'], $a['key']] <=> [$a['at'], $b['key']]);
            $sent = $this->send($rows, false);
            $sent = $this->send($rows, true) && $sent;
            if ($sent) {
                // A row rewritten during the run has a new value, so it stays for the next summary.
                foreach ($rows as $row) {
                    $this->store->delete(self::FEED, $row['key'], null, $row['value']);
                }
            }
        }
        if ($this->store->group(self::FEED, 1) !== []) {
            $this->queue();
        }
    }

    /**
     * @param list<array{key:string,value:string,kind:string,text:string,path:string,at:int}> $rows newest first
     *
     * @return bool false when a mail failed
     */
    private function send(array $rows, bool $moderators): bool
    {
        try {
            $recipients = $moderators ? ReviewRecipients::moderators() : ReviewRecipients::administrators();
            if ($moderators) {
                $rows = array_values(array_filter($rows, static fn (array $row): bool => !self::adminsOnly($row['kind']) && ReviewRecipients::moderatorsMayOpen(self::page($row['kind']))));
            }
            if ($rows === [] || $recipients === []) {
                return true;
            }
            $base = osc_admin_base_url(true);
            $list = '<ul>';
            foreach (array_slice($rows, 0, self::LIST) as $row) {
                $link  = $row['path'] === '' ? '' : osc_esc_html($base . $row['path']);
                $list .= '<li>' . osc_esc_html(self::label($row['kind'])) . ': ' . osc_esc_html($row['text'])
                    . ($link === '' ? '' : ' <a href="' . $link . '">' . $link . '</a>') . '</li>';
            }
            $list .= '</ul>';
            $more  = count($rows) - self::LIST;
            if ($more > 0) {
                $list .= '<p>' . osc_esc_html(sprintf(_n('%d more not shown', '%d more not shown', $more), $more)) . '</p>';
            }

            $queue  = ReviewQueue::getInstance();
            $counts = $queue->counts();
            $lines  = '';
            foreach ($queue->visible($moderators) as $kind) {
                $n = $counts[$kind->id] ?? 0;
                if ($n > 0) {
                    $url    = osc_esc_html($base . $kind->link);
                    $lines .= '<li><a href="' . $url . '">' . osc_esc_html($kind->text($n)) . '</a></li>';
                }
            }

            return CoreEmails::adminReviewSummary($list, $lines === '' ? '' : '<ul>' . $lines . '</ul>', count($rows), $recipients);
        } catch (\Throwable $e) {
            self::log('summary not sent', $e);

            return false;
        }
    }

    /**
     * @param \Closure():array{text:string,path:string} $describe
     */
    private function feed(string $kind, string $key, \Closure $describe, int $now): void
    {
        $stored = RateLimit::increment('review_feed', $kind, 3600, true, $now);
        if ($stored === null || $stored > self::KEEP) {
            return;
        }
        $note  = self::note($describe());
        $value = json_encode(['kind' => $kind, 'text' => $note['text'], 'path' => $note['path'], 'at' => $now], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->store->set(self::FEED, $key, (string) $value, $now + self::FEED_TTL, null, $now);
        $this->queue();
    }

    /** Queue the summary an hour from now, unless one already waits. */
    private function queue(): void
    {
        $jobs = JobQueue::getInstance();
        if ($jobs->enqueue(self::JOB, [], ['unique_key' => self::JOB, 'keep_existing' => true, 'delay' => 3600]) === 0
            && !$jobs->hasKey(self::JOB, self::JOB)) {
            self::log('summary not queued');
        }
    }

    /** Whether the mode and the kind's switch let a mail or row be written. */
    private function wanted(string $kind, bool $generic): bool
    {
        $spec = self::spec($kind);
        if ($spec === null || $spec['generic'] !== $generic) {
            self::log($kind . ' is not a ' . ($generic ? 'generic' : 'legacy') . ' kind');

            return false;
        }

        return self::mode() !== self::OFF && $spec['pref'] !== null && self::prefOn($spec['pref']);
    }

    /** Whether a mail goes now: each-time mode, within the kind's hourly limit. */
    private function direct(string $kind, int $now): bool
    {
        return self::mode() === self::EACH && RateLimit::hit('review_mail', $kind, self::max(), 3600, true, $now);
    }

    /**
     * @param array{0:string,1:string} $pref
     */
    private static function prefOn(array $pref): bool
    {
        return (bool) getPreference($pref[1], $pref[0]);
    }

    private static function mode(): string
    {
        $mode = (string) getPreference('admin_review_mail');

        return in_array($mode, [self::HOURLY, self::OFF], true) ? $mode : self::EACH;
    }

    private static function max(): int
    {
        $max = (string) getPreference('admin_review_mail_max');

        return $max === '' ? self::FLOOD : min(self::FLOOD_CAP, max(0, (int) $max));
    }

    /**
     * @param array<string,mixed> $note
     *
     * @return array{text:string,path:string}
     */
    private static function note(array $note): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) ($note['text'] ?? '')) ?? '');
        $path = (string) ($note['path'] ?? '');

        return [
            'text' => mb_strlen($text) > 80 ? rtrim(mb_substr($text, 0, 79)) . '…' : $text,
            'path' => str_starts_with($path, '?') ? $path : '',
        ];
    }

    private static function label(string $kind): string
    {
        return match ($kind) {
            'listing.new'           => osc_mode_text(__('New listing'), __('New product')),
            'listing.edited'        => osc_mode_text(__('Edited listing'), __('Edited product')),
            'comment.new'           => __('New comment'),
            'user.new'              => __('New user'),
            'listing.flagged'       => osc_mode_text(__('Listing hidden by the keyword filter'), __('Product hidden by the keyword filter')),
            'listing.reported'      => osc_mode_text(__('Reported listing'), __('Reported product')),
            'message.held'          => __('Message held for review'),
            'conversation.reported' => __('Reported conversation'),
            default                 => self::registeredLabel($kind),
        };
    }

    private static function registeredLabel(string $kind): string
    {
        try {
            $found = ReviewQueue::getInstance()->kind($kind);

            return $found === null ? $kind : $found->mailLabel();
        } catch (\Throwable) {
            return $kind;
        }
    }

    private static function log(string $message, ?\Throwable $e = null): void
    {
        error_log('ReviewMail: ' . $message . ($e === null ? '' : ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine()));
    }
}
