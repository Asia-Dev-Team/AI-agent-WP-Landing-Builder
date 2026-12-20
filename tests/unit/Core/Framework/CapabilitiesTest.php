<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Право trl_manage выдаётся фильтром user_has_cap (не хранится в ролях): администратору (manage_options) и
 * пользователю-агенту плагина AI-agent WP Access — его логин ai-agent с ролью ai-agent (ai_agent_access_is_agent_user()).
 * Без AI-agent WP Access роль ai-agent и право ai_agent_access не дают ничего (нет двери, списка маршрутов и лимита —
 * доступ закрыт); другой пользователь с ролью агента — тоже нет; обычному пользователю — нет; другие права фильтр
 * не трогает.
 */
#[CoversClass(Capabilities::class)]
final class CapabilitiesTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        add_role('administrator', 'Administrator', ['manage_options' => true, 'edit_posts' => true]);
        add_role('editor', 'Editor', ['edit_posts' => true, 'edit_others_posts' => true]);
        add_role('ai-agent', 'AI Agent', ['read' => true, 'ai_agent_access' => true]);
        add_role('agent-cap-only', 'Custom', ['read' => true, 'ai_agent_access' => true]);
        add_role('subscriber', 'Subscriber', ['read' => true]);
        Capabilities::boot();
    }

    /** Функция плагина AI-agent WP Access — на весь процесс, поэтому только в отдельном. */
    private static function loadAgentAccessPlugin(): void
    {
        self::assertFalse(function_exists('ai_agent_access_is_agent_user'), 'предпосылка: в процессе теста функции ещё нет');
        eval('function ai_agent_access_is_agent_user($user) { $GLOBALS["trl_test_agent_checks"][] = $user->user_login; '
            . 'return $user instanceof WP_User && $user->user_login === "ai-agent" && in_array("ai-agent", (array) $user->roles, true); }');
    }

    public function testBootRegistersFilterWithFourArguments(): void
    {
        self::assertSame(10, has_filter('user_has_cap', [Capabilities::class, 'filter']));
        self::assertSame(4, $GLOBALS['trl_test_wp']['filters']['user_has_cap'][10][Capabilities::class . '::filter'][1]);
    }

    public function testConstantsMatchTheAgentAccessPlugin(): void
    {
        // роль ai-agent и право ai_agent_access — контракт плагина AI-agent WP Access
        self::assertSame('trl_manage', Capabilities::MANAGE);
        self::assertSame('ai-agent', Capabilities::AGENT_ROLE);
        self::assertSame('ai_agent_access', Capabilities::AGENT_CAP);
    }

    public function testAdministratorGetsManage(): void
    {
        self::assertTrue((new \WP_User(1, 'admin', ['administrator']))->has_cap(Capabilities::MANAGE));
    }

    public function testWithoutAgentAccessPluginAgentRoleAndCapGetNothing(): void
    {
        self::assertFalse(function_exists('ai_agent_access_is_agent_user'), 'предпосылка: AI-agent WP Access не загружен');
        self::assertFalse((new \WP_User(2, 'ai-agent', ['ai-agent']))->has_cap(Capabilities::MANAGE), 'роль агента без AI-agent WP Access — нет (fail closed)');
        self::assertFalse((new \WP_User(3, 'custom', ['agent-cap-only']))->has_cap(Capabilities::MANAGE), 'право ai_agent_access без AI-agent WP Access — нет');
        self::assertTrue((new \WP_User(1, 'admin', ['administrator']))->has_cap(Capabilities::MANAGE), 'администратор — как обычно');
    }

    public function testOrdinaryUsersDoNotGetManage(): void
    {
        self::assertFalse((new \WP_User(4, 'editor', ['editor']))->has_cap(Capabilities::MANAGE));
        self::assertFalse((new \WP_User(5, 'sub', ['subscriber']))->has_cap(Capabilities::MANAGE));
        self::assertFalse((new \WP_User(0))->has_cap(Capabilities::MANAGE), 'гость');
    }

    public function testFilterTouchesOnlyItsCapability(): void
    {
        $admin = new \WP_User(1, 'admin', ['administrator']);
        $allcaps = ['manage_options' => true, 'edit_posts' => true, 'administrator' => true];
        self::assertSame($allcaps, Capabilities::filter($allcaps, ['edit_posts'], ['edit_posts', 1], $admin), 'чужое право — без изменений');
        $out = Capabilities::filter($allcaps, [Capabilities::MANAGE], [Capabilities::MANAGE, 1], $admin);
        self::assertSame($allcaps + [Capabilities::MANAGE => true], $out, 'добавлено только trl_manage');

        $agent = new \WP_User(2, 'ai-agent', ['ai-agent']);
        self::assertFalse($agent->has_cap('edit_posts'), 'агенту не выдаются права WordPress');
        self::assertFalse($agent->has_cap('manage_options'));
    }

    public function testFilterDoesNotRevokeAndIgnoresFalseCaps(): void
    {
        $user = new \WP_User(6, 'x', ['subscriber']);
        self::assertSame([Capabilities::MANAGE => true], Capabilities::filter([Capabilities::MANAGE => true], [Capabilities::MANAGE], [], $user), 'выданное другим способом не отбирается');
        self::assertSame(['manage_options' => false, 'ai_agent_access' => false], Capabilities::filter(['manage_options' => false, 'ai_agent_access' => false], [Capabilities::MANAGE], [], $user), 'false-права не считаются');
    }

    public function testRoleIsNotWrittenIntoRoles(): void
    {
        (new \WP_User(1, 'admin', ['administrator']))->has_cap(Capabilities::MANAGE);
        self::assertFalse(get_role('ai-agent')->has_cap(Capabilities::MANAGE));
        self::assertFalse(wp_roles()->get_role('administrator')->has_cap(Capabilities::MANAGE));
    }

    public function testCurrentUsesCurrentUserCan(): void
    {
        self::assertFalse(Capabilities::current());
        $GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
        self::assertTrue(Capabilities::current());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWithAgentAccessPluginOnlyItsAgentUserGetsManage(): void
    {
        self::loadAgentAccessPlugin();
        self::assertTrue((new \WP_User(2, 'ai-agent', ['ai-agent']))->has_cap(Capabilities::MANAGE), 'пользователь-агент AI-agent WP Access');
        self::assertFalse((new \WP_User(9, 'impostor', ['ai-agent']))->has_cap(Capabilities::MANAGE), 'другой пользователь с ролью агента — нет');
        self::assertFalse((new \WP_User(3, 'custom', ['agent-cap-only']))->has_cap(Capabilities::MANAGE), 'право ai_agent_access без пользователя-агента — нет');
        self::assertFalse((new \WP_User(10, 'ai-agent', ['agent-cap-only']))->has_cap(Capabilities::MANAGE), 'логин ai-agent без роли ai-agent — нет');
        self::assertTrue((new \WP_User(1, 'admin', ['administrator']))->has_cap(Capabilities::MANAGE), 'администратор — без проверки агента');
        self::assertFalse((new \WP_User(4, 'editor', ['editor']))->has_cap(Capabilities::MANAGE));
        self::assertSame(['ai-agent', 'impostor', 'custom', 'ai-agent'], $GLOBALS['trl_test_agent_checks'],
            'функция спрашивается только для обладателей роли или права агента (не для администратора и редактора)');

        $agent = new \WP_User(2, 'ai-agent', ['ai-agent']);
        $out = Capabilities::filter(['read' => true, 'ai_agent_access' => true], [Capabilities::MANAGE], [Capabilities::MANAGE, 2], $agent);
        self::assertSame(['read' => true, 'ai_agent_access' => true, Capabilities::MANAGE => true], $out, 'агенту — только trl_manage');
        self::assertFalse($agent->has_cap('edit_posts'));
    }
}
