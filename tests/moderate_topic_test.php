<?php
/**
 * Unit tests for the topic moderation verbs (lock, unlock, hide, delete, restore).
 *
 * @copyright (c) 2026 HugMesh Systems
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace hugmesh\forumapi\tests;

use hugmesh\forumapi\service\posting_service;
use PHPUnit\Framework\TestCase;

/** Records every SQL statement the service runs. */
class recording_db
{
    public $sql = [];
    public function sql_query($sql) { $this->sql[] = $sql; return 'rs'; }
    public function sql_fetchrow($r) { return false; }
    public function sql_freeresult($r) { }
}

/** Records every set_topic_visibility() call. */
class recording_visibility
{
    public $calls = [];
    public function set_topic_visibility($state, $topic_id, $forum_id, $user_id, $time, $reason)
    {
        $this->calls[] = ['state' => $state, 'topic' => $topic_id, 'forum' => $forum_id, 'reason' => $reason];
    }
}

/**
 * Topic moderation verbs. The UI offers Lock/Unlock; the extension used to accept only
 * hide|lock|delete, so "Unlock topic" answered 400 and a locked topic stayed locked. restore
 * undoes a hide/delete.
 */
class moderate_topic_test extends TestCase
{
    private function svc(recording_db $db, recording_visibility $vis): posting_service
    {
        return new posting_service($db, null, null, $vis, null, 'phpbb_', '/nonexistent/', 'php');
    }

    private const TOPIC = ['topic_id' => 7, 'forum_id' => 3];

    public function test_lock_sets_the_locked_status(): void
    {
        $db = new recording_db(); $vis = new recording_visibility();
        $this->svc($db, $vis)->moderate_topic(self::TOPIC, 'lock', 9);
        $this->assertCount(1, $db->sql);
        $this->assertStringContainsString('topic_status = 1', $db->sql[0]);
        $this->assertStringContainsString('topic_id = 7', $db->sql[0]);
        $this->assertSame([], $vis->calls);
    }

    public function test_unlock_sets_the_unlocked_status(): void
    {
        $db = new recording_db(); $vis = new recording_visibility();
        $this->svc($db, $vis)->moderate_topic(self::TOPIC, 'unlock', 9);
        $this->assertCount(1, $db->sql);
        $this->assertStringContainsString('topic_status = 0', $db->sql[0]);
        $this->assertStringContainsString('topic_id = 7', $db->sql[0]);
        $this->assertSame([], $vis->calls);
    }

    public function test_hide_and_delete_soft_delete_the_topic(): void
    {
        foreach (['hide', 'delete'] as $verb) {
            $db = new recording_db(); $vis = new recording_visibility();
            $this->svc($db, $vis)->moderate_topic(self::TOPIC, $verb, 9, 'spam');
            $this->assertSame([], $db->sql, $verb);
            $this->assertCount(1, $vis->calls, $verb);
            $this->assertSame(2, $vis->calls[0]['state'], "$verb -> ITEM_DELETED");
            $this->assertSame('spam', $vis->calls[0]['reason']);
        }
    }

    public function test_restore_makes_the_topic_visible_again(): void
    {
        $db = new recording_db(); $vis = new recording_visibility();
        $this->svc($db, $vis)->moderate_topic(self::TOPIC, 'restore', 9, 'mistake');
        $this->assertSame([], $db->sql);
        $this->assertCount(1, $vis->calls);
        $this->assertSame(1, $vis->calls[0]['state'], 'ITEM_APPROVED');
        $this->assertSame(7, $vis->calls[0]['topic']);
        $this->assertSame(3, $vis->calls[0]['forum']);
    }

    public function test_the_controller_whitelist_names_every_verb(): void
    {
        $src = file_get_contents(__DIR__ . '/../controller/write_controller.php');
        $this->assertStringContainsString("['hide', 'lock', 'unlock', 'delete', 'restore']", $src);
    }
}
