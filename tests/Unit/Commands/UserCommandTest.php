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
 * @brief Email validation and temporary password of the users import
 */

namespace APP\plugins\importexport\csv\tests\Unit\Commands;

use APP\core\Application;
use APP\facades\Repo;
use APP\journal\Journal;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\classes\commands\UserCommand;
use APP\plugins\importexport\csv\classes\validations\RequiredUserHeaders;
use APP\plugins\importexport\csv\shared\handlers\ZipExtractor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\security\Role;
use PKP\user\User;
use PKP\userGroup\UserGroup;

#[CoversClass(UserCommand::class)]
class UserCommandTest extends BaseTestCase
{
    private Journal $journal;
    private User $admin;
    private string $sourceDir;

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

    private function importUser(string $email, bool $dryMode, string $tempPassword = ''): array
    {
        $role = UserGroup::withContextIds([$this->journal->getId()])->withRoleIds([Role::ROLE_ID_AUTHOR])->first()->name[$this->journal->getPrimaryLocale()];
        $row = ['journalPath' => $this->journal->getPath(), 'firstname' => 'Ana', 'lastname' => 'Silva', 'email' => $email, 'country' => 'BR', 'tempPassword' => $tempPassword, 'roles' => $role];

        $csv = fopen("{$this->sourceDir}/users.csv", 'w');
        fputcsv($csv, RequiredUserHeaders::$userHeaders, escape: '');
        fputcsv($csv, array_map(fn (string $header) => $row[$header] ?? '', RequiredUserHeaders::$userHeaders), escape: '');
        fclose($csv);

        ob_start();
        try {
            return (new UserCommand($this->sourceDir, $this->admin, false, $dryMode))->run();
        } finally {
            ob_end_clean();
        }
    }

    #[DataProvider('invalidEmails')]
    public function testInvalidEmailRejectsTheRow(string $email): void
    {
        foreach ([false, true] as $dryMode) {
            $result = $this->importUser($email, $dryMode);

            $this->assertSame(1, $result['failedRows']);
            $this->assertStringContainsString('invalidEmail', file_get_contents("{$this->sourceDir}/invalid_users.csv"));
        }
        $this->assertNull(Repo::user()->getByEmail($email, true));
    }

    public static function invalidEmails(): array
    {
        return ['no at sign' => ['ana.example.org'], 'space inside' => ['ana silva@example.org'], 'no domain' => ['ana@']];
    }

    public function testValidEmailIsImported(): void
    {
        $email = 'ana.' . bin2hex(random_bytes(6)) . '@example.org';

        $this->assertSame(0, $this->importUser($email, false)['failedRows']);
        $this->assertNotNull(Repo::user()->getByEmail($email));
    }

    #[DataProvider('emptyTempPasswords')]
    public function testNewUserWithoutTempPasswordGetsAGeneratedOne(string $tempPassword): void
    {
        $email = 'ana.' . bin2hex(random_bytes(6)) . '@example.org';

        $this->assertSame(0, $this->importUser($email, false, $tempPassword)['failedRows']);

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

        $this->assertSame(0, $this->importUser($email, false, 'temppassword123')['failedRows']);
        $this->assertTrue(password_verify('temppassword123', Repo::user()->getByEmail($email)->getPassword()));
    }
}
