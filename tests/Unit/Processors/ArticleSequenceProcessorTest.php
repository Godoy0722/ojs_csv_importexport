<?php

/**
 * @file plugins/importexport/csv/tests/Unit/Processors/ArticleSequenceProcessorTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ArticleSequenceProcessorTest
 *
 * @brief Tests for ordering the articles of an issue by their pages.
 */

namespace APP\plugins\importexport\csv\tests\Unit\Processors;

use APP\plugins\importexport\csv\classes\processors\ArticleSequenceProcessor;
use APP\plugins\importexport\csv\shared\tests\BaseTestCase;

class ArticleSequenceProcessorTest extends BaseTestCase
{
    public function testKeepsCsvOrderWithoutPages(): void
    {
        $this->assertSame([3, 1, 2], ArticleSequenceProcessor::sort([3 => '', 1 => '', 2 => '']));
    }

    public function testSortsNumericPagesNumerically(): void
    {
        $this->assertSame([2, 3, 1], ArticleSequenceProcessor::sort([1 => '100-120', 2 => '9-20', 3 => '21-99']));
    }

    public function testRomanNumeralsComeBeforeNumbers(): void
    {
        $this->assertSame(
            [4, 2, 3, 1],
            ArticleSequenceProcessor::sort([1 => '1-10', 2 => 'iv-viii', 3 => 'IX-XII', 4 => 'i-iii'])
        );
    }

    public function testSingleLettersAreLettersWhenTheIssueIsLettered(): void
    {
        $this->assertSame([2, 1, 4, 3], ArticleSequenceProcessor::sort([1 => 'c', 2 => 'a', 3 => 'i', 4 => 'd']));
    }

    public function testRomanNumeralsComeBeforeLettersAndLettersBeforeNumbers(): void
    {
        $this->assertSame(
            [3, 4, 2, 1],
            ArticleSequenceProcessor::sort([1 => '1-5', 2 => 'e2-e10', 3 => 'ii', 4 => 'A1-A4'])
        );
    }

    public function testEndPageThenCsvOrderBreakTies(): void
    {
        $this->assertSame([2, 1, 3], ArticleSequenceProcessor::sort([1 => '5-9', 2 => '5', 3 => '5-9']));
    }

    public function testArticlesWithoutPagesComeLastInCsvOrder(): void
    {
        $this->assertSame([2, 4, 1, 3], ArticleSequenceProcessor::sort([1 => '', 2 => '3-4', 3 => '', 4 => '7']));
    }

    public function testLetterPrefixedPagesSortNaturally(): void
    {
        $this->assertSame([2, 1], ArticleSequenceProcessor::sort([1 => 'e10', 2 => 'e9']));
    }
}
