<?php

namespace DreamFactory\Core\Scheduler\Tests;

use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Scheduler\Components\RunAsSession;
use DreamFactory\Core\Testing\TestCase;
use DreamFactory\Core\Utility\Session;

/**
 * A run-as identity without a role gets a message naming the app (and the user) and saying
 * what to change.
 */
class RunAsSessionMessageTest extends TestCase
{
    const EMAIL = 'runas-message@example.com';

    protected $apps = [];
    protected $userId;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        $roleId = Role::create(['name' => 'runas_msg_role', 'is_active' => true])->id;
        foreach (['plain' => null, 'with_default' => $roleId] as $name => $role) {
            $this->apps[$name] = App::create([
                'name'      => "runas_msg_$name",
                'api_key'   => bin2hex(random_bytes(32)),
                'role_id'   => $role,
                'is_active' => true,
                'type'      => 0,
            ])->id;
        }
        $this->userId = User::create([
            'name'       => 'Run As',
            'first_name' => 'Run',
            'last_name'  => 'As',
            'email'      => static::EMAIL,
            'is_active'  => true,
        ])->id;
    }

    public function tearDown(): void
    {
        $this->cleanUp();
        Session::flush();

        parent::tearDown();
    }

    protected function cleanUp()
    {
        User::whereEmail(static::EMAIL)->delete();
        App::where('name', 'like', 'runas_msg_%')->delete();
        Role::whereName('runas_msg_role')->delete();
    }

    public function testUserWithoutRoleForTheApp()
    {
        Session::flush();
        $message = RunAsSession::apply($this->apps['plain'], $this->userId);

        $this->assertStringStartsWith(
            "Scheduled task runs as user id {$this->userId} through app 'runas_msg_plain' (id {$this->apps['plain']}), " .
            'but no role is assigned to the user for this app and the app has no default role.',
            $message
        );
        $this->assertStringContainsString('Assign the user a role for this app', $message);
        $this->assertStringNotContainsString(static::EMAIL, $message);
    }

    public function testAppWithoutDefaultRole()
    {
        Session::flush();
        $message = RunAsSession::apply($this->apps['plain']);

        $this->assertStringStartsWith(
            "Scheduled task runs through app 'runas_msg_plain' (id {$this->apps['plain']}), which has no default role.",
            $message
        );
    }

    public function testNoMessageWhenARoleApplies()
    {
        Session::flush();
        $this->assertNull(RunAsSession::apply($this->apps['with_default'], $this->userId));

        Session::flush();
        $this->assertNull(RunAsSession::apply($this->apps['with_default']));
    }

    public function testNoMessageForAdmin()
    {
        User::whereId($this->userId)->update(['is_sys_admin' => true]);

        Session::flush();
        $this->assertNull(RunAsSession::apply($this->apps['plain'], $this->userId));
    }

    public function testNoMessageWithoutIdentity()
    {
        Session::flush();
        $this->assertNull(RunAsSession::apply());
    }

    public function testCommandPrintsTheMessageAfterTheResult()
    {
        Session::flush();
        \Artisan::call('df:scheduled-request', [
            '--verb'     => 'GET',
            '--service'  => 'system',
            '--resource' => 'role',
            '--app-id'   => $this->apps['plain'],
            '--user-id'  => $this->userId,
        ]);
        $lines = array_values(array_filter(array_map('trim', explode("\n", \Artisan::output()))));

        $this->assertNotEmpty($lines);
        $this->assertStringStartsNotWith('Scheduled task runs as', $lines[0]);
        $this->assertStringStartsWith('Scheduled task runs as user id ' . $this->userId, end($lines));
    }
}
