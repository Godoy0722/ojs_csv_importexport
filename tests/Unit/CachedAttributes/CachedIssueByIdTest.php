<?php

/**
 * @file plugins/importexport/csv/tests/Unit/CachedAttributes/CachedIssueByIdTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CachedIssueByIdTest
 *
 * @brief An extra-locale row reuses the issue instance other rows already hold
 */

namespace APP\plugins\importexport\csv\tests\Unit\CachedAttributes;

use APP\issue\Issue;
use APP\plugins\importexport\csv\classes\cachedAttributes\CachedEntities;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CachedEntities::class)]
class CachedIssueByIdTest extends BaseTestCase
{
    public function testReturnsTheInstanceCachedUnderAnyKey(): void
    {
        $other = new Issue();
        $other->setId(5);
        $cached = new Issue();
        $cached->setId(7);
        CachedEntities::$issues['title:Missing'] = null;
        CachedEntities::$issues['title:Other'] = $other;
        CachedEntities::$issues['title:Bilingual Issue_vol:5_num:4_year:2025'] = $cached;

        $this->assertSame($cached, CachedEntities::getCachedIssueById(7, 1));
    }
}
