<?php
/**
 * Unit tests for the moderator copy of the moderation queue (forum-ui#23):
 * GET /moderation/queue and POST /moderation/posts/{id}/approve|reject.
 *
 * A forum moderator (ROLE_MOD) may list, approve and reject queued posts; a plain user
 * may not; the admin routes still refuse a moderator. Runs WITHOUT a live phpBB: the
 * services are PHPUnit mocks and principal() is fixed by a probe subclass.
 *
 * @copyright (c) 2026 HugMesh Systems
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace hugmesh\forumapi\tests;

use hugmesh\forumapi\auth\authenticator;
use hugmesh\forumapi\auth\jwks_provider;
use hugmesh\forumapi\auth\jwt_verifier;
use hugmesh\forumapi\auth\principal;
use hugmesh\forumapi\controller\admin_controller;
use hugmesh\forumapi\service\admin_service;
use hugmesh\forumapi\service\forum_repository;
use hugmesh\forumapi\service\posting_service;
use hugmesh\forumapi\service\user_mapper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;

/** admin_controller with a fixed caller instead of a verified JWT. */
class fixed_caller_admin_controller extends admin_controller
{
    /** @var principal */
    public $caller;

    protected function principal()
    {
        return $this->caller;
    }
}

class moderator_queue_test extends TestCase
{
    private $repo;
    private $posting;
    private $users;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(forum_repository::class);
        $this->posting = $this->createMock(posting_service::class);
        $this->users = $this->createMock(user_mapper::class);
    }

    private function controller(array $authorities): fixed_caller_admin_controller
    {
        $provider = new jwks_provider('https://issuer.test/jwks', function () {
            return ['keys' => []];
        });
        $verifier = new jwt_verifier($provider, 'https://issuer.test', '', 30);
        $c = new fixed_caller_admin_controller(
            new authenticator($verifier),
            $this->users,
            $this->repo,
            $this->createMock(admin_service::class),
            $this->posting
        );
        $c->caller = new principal('sub-1', 'Mod One', 'mod@example.test', 'https://issuer.test', $authorities);
        return $c;
    }

    private const MOD = [principal::ROLE_USER, principal::ROLE_MOD, principal::ROLE_FORUM];
    private const USER = [principal::ROLE_USER, principal::ROLE_FORUM];

    public function test_moderator_lists_the_queue(): void
    {
        $items = [['id' => '41', 'topicId' => 7, 'authorSubject' => 'u-2', 'excerpt' => 'hi', 'state' => 'pending']];
        $this->repo->method('moderation_queue')->willReturn($items);

        $r = $this->controller(self::MOD)->moderator_queue();

        $this->assertInstanceOf(JsonResponse::class, $r);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame($items, json_decode($r->getContent(), true));
    }

    public function test_plain_user_cannot_list_the_queue(): void
    {
        $this->repo->expects($this->never())->method('moderation_queue');
        $r = $this->controller(self::USER)->moderator_queue();
        $this->assertSame(403, $r->getStatusCode());
    }

    public function test_moderator_approves_a_queued_post(): void
    {
        $this->repo->method('get_post_row')->with(41)->willReturn(['post_id' => 41, 'topic_id' => 7]);
        $this->repo->method('get_topic_row')->with(7)->willReturn(['topic_id' => 7, 'forum_id' => 3]);
        $this->users->method('ensure_user')->willReturn(9);
        $this->posting->expects($this->once())->method('approve_post')
            ->with(['post_id' => 41, 'topic_id' => 7], ['topic_id' => 7, 'forum_id' => 3], 9);
        $this->posting->expects($this->never())->method('reject_post');

        $r = $this->controller(self::MOD)->moderator_approve('41');
        $this->assertSame(204, $r->getStatusCode());
    }

    public function test_moderator_rejects_a_queued_post(): void
    {
        $this->repo->method('get_post_row')->willReturn(['post_id' => 41, 'topic_id' => 7]);
        $this->repo->method('get_topic_row')->willReturn(['topic_id' => 7, 'forum_id' => 3]);
        $this->users->method('ensure_user')->willReturn(9);
        $this->posting->expects($this->once())->method('reject_post');
        $this->posting->expects($this->never())->method('approve_post');

        $r = $this->controller(self::MOD)->moderator_reject('41');
        $this->assertSame(204, $r->getStatusCode());
    }

    public function test_missing_queued_post_is_404(): void
    {
        $this->repo->method('get_post_row')->willReturn(null);
        $this->posting->expects($this->never())->method('approve_post');
        $r = $this->controller(self::MOD)->moderator_approve('404');
        $this->assertSame(404, $r->getStatusCode());
    }

    public function test_plain_user_cannot_approve_or_reject(): void
    {
        $this->posting->expects($this->never())->method('approve_post');
        $this->posting->expects($this->never())->method('reject_post');
        $c = $this->controller(self::USER);
        $this->assertSame(403, $c->moderator_approve('41')->getStatusCode());
        $this->assertSame(403, $c->moderator_reject('41')->getStatusCode());
    }

    public function test_admin_routes_still_refuse_a_moderator(): void
    {
        $this->repo->expects($this->never())->method('moderation_queue');
        $this->posting->expects($this->never())->method('approve_post');
        $c = $this->controller(self::MOD);
        $this->assertSame(403, $c->moderation_queue()->getStatusCode());
        $this->assertSame(403, $c->approve('41')->getStatusCode());
        $this->assertSame(403, $c->reject('41')->getStatusCode());
    }

    public function test_admin_still_uses_the_admin_routes(): void
    {
        $this->repo->method('get_post_row')->willReturn(['post_id' => 41, 'topic_id' => 7]);
        $this->repo->method('get_topic_row')->willReturn(['topic_id' => 7, 'forum_id' => 3]);
        $this->users->method('ensure_user')->willReturn(1);
        $this->posting->expects($this->once())->method('approve_post');
        $r = $this->controller([principal::ROLE_USER, principal::ROLE_ADMIN])->approve('41');
        $this->assertSame(204, $r->getStatusCode());
    }
}
