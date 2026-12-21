<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Cms;
use CraftCms\Cms\User\Users;
use Inertia\Testing\AssertableInertia;
use PutYourLightsOn\Blitz\Http\Middleware\RedirectToWelcome;

require_once __DIR__ . '/CraftTestCase.php';

class WelcomeTest extends CraftTestCase
{
    public function testWelcomeSettingsShowTheSetupStepsAndRemainEditable(): void
    {
        $this->signIn();
        $path = '/admin/settings/plugins/blitz';

        $this->get($path)->assertSuccessful()->assertInertia(fn(AssertableInertia $page) => $page
            ->where('ui.nodes.0.children.0.control.path', ['settings', 'cachingEnabled'])->etc());
        $this->get($path . '?welcome=1')->assertSuccessful()->assertInertia(fn(AssertableInertia $page) => $page
            ->where('ui.nodes.0.children.0.uid', 'blitz-welcome')
            ->where('ui.nodes.0.children.1.props.content', 'Get started in three simple steps:')
            ->where('ui.nodes.0.children.2.children.1.children.0.control.path', ['settings', 'cachingEnabled'])
            ->where('ui.nodes.0.children.2.children.1.children.0.control.mode', 'editable')->etc());

        $this->postJson($path . '/render-ui', [
            'scope' => ['settings'],
            'values' => ['cachingEnabled' => true],
        ], ['Referer' => url($path . '?welcome=1')])->assertSuccessful()
            ->assertJsonPath('ui.nodes.0.children.0.uid', 'blitz-welcome');
    }

    public function testPluginStoreReturnRedirectsOnceToTheWelcomeScreen(): void
    {
        $this->signIn();
        $this->withSession([RedirectToWelcome::SESSION_KEY => true])
            ->get('/admin/settings/plugins')
            ->assertRedirect(RedirectToWelcome::url())
            ->assertSessionMissing(RedirectToWelcome::SESSION_KEY);
    }

    private function signIn(): void
    {
        $user = app(Users::class)->getUserByUsernameOrEmail('blitz-tests');
        self::assertNotNull($user);
        $this->actingAs($user, Cms::config()->security->getAuthGuard());
    }
}
