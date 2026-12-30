<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Commands/UserCommandTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UserCommandTest
 *
 * @brief Temporary password of the users import
 */

namespace APP\plugins\importexport\csv\tests\Unit\Commands;

use APP\core\Application;
use APP\facades\Repo;
use APP\journal\Journal;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\commands\UserCommand;
use APP\plugins\importexport\csv\classes\handlers\ZipExtractor;
use APP\plugins\importexport\csv\classes\validations\RequiredUserHeaders;
use Illuminate\Support\Facades\DB;
use PKP\core\Registry;
use PKP\security\Role;
use PKP\session\Session;
use PKP\tests\PKPTestCase;
use PKP\user\User;

/**
 * @covers \APP\plugins\importexport\csv\classes\commands\UserCommand
 */
class UserCommandTest extends PKPTestCase
{
    private Journal $journal;
    private User $admin;
    private string $sourceDir;

    protected function getMockedRegistryKeys(): array
    {
        return [...parent::getMockedRegistryKeys(), 'session', 'user'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $journal = Application::getContextDAO()->getAll()->next();
        $admin = Repo::user()->getCollector()->filterByRoleIds([Role::ROLE_ID_SITE_ADMIN])->getMany()->first();
        if (!$journal || !$admin) {
            $this->markTestSkipped('Needs an install with a journal and a site administrator.');
        }
        $this->journal = $journal;
        $this->admin = $admin;

        $this->sourceDir = sys_get_temp_dir() . '/csv_user_command_test_' . bin2hex(random_bytes(8));
        mkdir($this->sourceDir);

        // The PHPUnit bootstrap turns sessions off, so the request gets one that is never stored.
        $session = new Session();
        Registry::set('session', $session);
        Registry::set('user', $admin);
        $this->mockRequest(userId: $admin->getId());
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->sourceDir)) {
            DB::rollBack();
            ZipExtractor::deleteDirectory($this->sourceDir);
        }
        CachedEntities::reset();
        parent::tearDown();
    }

    private function importUser(string $email, string $tempPassword): array
    {
        $role = Repo::userGroup()->getByRoleIds([Role::ROLE_ID_AUTHOR], $this->journal->getId())->first()->getName($this->journal->getPrimaryLocale());
        $row = ['journalPath' => $this->journal->getPath(), 'firstname' => 'Ana', 'lastname' => 'Silva', 'email' => $email, 'country' => 'BR', 'tempPassword' => $tempPassword, 'roles' => $role];

        $csv = fopen("{$this->sourceDir}/users.csv", 'w');
        fputcsv($csv, RequiredUserHeaders::$userHeaders, escape: '');
        fputcsv($csv, array_map(fn (string $header) => $row[$header] ?? '', RequiredUserHeaders::$userHeaders), escape: '');
        fclose($csv);

        ob_start();
        try {
            return (new UserCommand($this->sourceDir, $this->admin, false))->run();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @dataProvider emptyTempPasswords
     */
    public function testNewUserWithoutTempPasswordGetsAGeneratedOne(string $tempPassword): void
    {
        $email = 'ana.' . bin2hex(random_bytes(6)) . '@example.org';

        $this->assertSame(0, $this->importUser($email, $tempPassword)['failedRows']);

        $user = Repo::user()->getByEmail($email);
        $this->assertNotEmpty($user->getPassword());
        $this->assertFalse(password_verify('', $user->getPassword()), 'The account was created with a blank password.');
        $this->assertTrue((bool) $user->getMustChangePassword());
    }

    public static function emptyTempPasswords(): array
    {
        return ['empty' => [''], 'only spaces' => ['   ']];
    }

    public function testNewUserKeepsTheTempPasswordOfTheCsv(): void
    {
        $email = 'ana.' . bin2hex(random_bytes(6)) . '@example.org';

        $this->assertSame(0, $this->importUser($email, 'temppassword123')['failedRows']);
        $this->assertTrue(password_verify('temppassword123', Repo::user()->getByEmail($email)->getPassword()));
    }
}
