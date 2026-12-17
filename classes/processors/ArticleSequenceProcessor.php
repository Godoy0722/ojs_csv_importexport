<?php

/**
 * @file plugins/importexport/csv/classes/processors/ArticleSequenceProcessor.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ArticleSequenceProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Orders the articles of each imported issue by their pages, falling back to their current and CSV row order.
 */

namespace APP\plugins\importexport\csv\classes\processors;

use APP\facades\Repo;
use APP\publication\Publication;
use Illuminate\Support\Facades\DB;

class ArticleSequenceProcessor
{
    private const ROMAN_NUMERAL = '/^m{0,3}(cm|cd|d?c{0,3})(xc|xl|l?x{0,3})(ix|iv|v?i{0,3})$/i';

    private const ROMAN_RANK = 0;
    private const LETTER_RANK = 1;
    private const NUMBER_RANK = 2;
    private const NO_PAGE_RANK = 3;

    /**
     * Reorder every article of each issue that received rows. Articles without pages keep their
     * current order, with the existing ones first and the imported ones after them in CSV row order.
     *
     * @param array<int, array<int, true>> $importedPublicationIds issueId => [publicationId => true], in CSV row order
     */
    public static function apply(array $importedPublicationIds): void
    {
        foreach ($importedPublicationIds as $issueId => $publicationIdsInCsvOrder) {
            $csvPositions = array_flip(array_keys($publicationIdsInCsvOrder));
            $currentOrderKey = fn (Publication $publication) => isset($csvPositions[$publication->getId()])
                ? [1, $csvPositions[$publication->getId()], 0]
                : [0, $publication->getData('seq'), $publication->getId()];

            $publications = [];
            $publicationIds = DB::table('publication_settings')
                ->where('setting_name', 'issueId')
                ->where('setting_value', (string) $issueId)
                ->pluck('publication_id');
            foreach ($publicationIds as $publicationId) {
                $publications[$publicationId] = Repo::publication()->get($publicationId);
            }
            uasort($publications, fn (Publication $a, Publication $b) => $currentOrderKey($a) <=> $currentOrderKey($b));

            $pagesByPublication = array_map(fn (Publication $publication) => (string) $publication->getData('pages'), $publications);
            foreach (self::sort($pagesByPublication) as $index => $publicationId) {
                PublicationProcessor::updatePublicationAttribute($publications[$publicationId], 'seq', $index + 1);
            }
        }
    }

    /**
     * Sort by start page, then end page, then the given order. Pages are stored as "start-end" or "start".
     *
     * @param array<int, string> $pagesByPublication publicationId => pages, in their order before sorting
     *
     * @return int[] Publication ids in table of contents order
     */
    public static function sort(array $pagesByPublication): array
    {
        $pageRanges = array_map(
            function (string $pages) {
                [$startPage, $endPage] = array_map('trim', array_pad(explode('-', $pages, 2), 2, ''));
                return [$startPage, $endPage === '' ? $startPage : $endPage];
            },
            $pagesByPublication
        );
        $singleLettersAreLetters = self::hasSingleLetterPageOutsideRomanNumerals($pageRanges);

        $sortKeys = [];
        $position = 0;
        foreach ($pageRanges as $publicationId => [$startPage, $endPage]) {
            $sortKeys[$publicationId] = [
                self::pageKey($startPage, $singleLettersAreLetters),
                self::pageKey($endPage, $singleLettersAreLetters),
                $position++,
            ];
        }

        uasort($sortKeys, fn (array $a, array $b) => self::comparePageKeys($a[0], $b[0])
            ?: self::comparePageKeys($a[1], $b[1])
            ?: $a[2] <=> $b[2]);

        return array_keys($sortKeys);
    }

    /**
     * A single letter such as "c" or "i" is both a letter and a roman numeral. It is read as a
     * letter when the issue also has pages lettered with one letter that is not a roman numeral.
     *
     * @param array<int, string[]> $pageRanges
     */
    private static function hasSingleLetterPageOutsideRomanNumerals(array $pageRanges): bool
    {
        foreach (array_merge(...array_values($pageRanges)) as $page) {
            if (preg_match('/^\pL$/u', $page) && !preg_match(self::ROMAN_NUMERAL, $page)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{int, int|string} Rank of the kind of page number, and the value to compare within it */
    private static function pageKey(string $page, bool $singleLettersAreLetters): array
    {
        return match (true) {
            $page === '' => [self::NO_PAGE_RANK, ''],
            ctype_digit($page[0]) => [self::NUMBER_RANK, $page],
            preg_match(self::ROMAN_NUMERAL, $page) && !($singleLettersAreLetters && mb_strlen($page) === 1)
                => [self::ROMAN_RANK, self::romanToInt($page)],
            default => [self::LETTER_RANK, $page],
        };
    }

    private static function comparePageKeys(array $a, array $b): int
    {
        if ($a[0] !== $b[0]) {
            return $a[0] <=> $b[0];
        }

        return is_int($a[1]) ? $a[1] <=> $b[1] : strnatcasecmp($a[1], $b[1]);
    }

    private static function romanToInt(string $roman): int
    {
        $values = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100, 'd' => 500, 'm' => 1000];
        $digits = array_map(fn (string $digit) => $values[$digit], str_split(strtolower($roman)));

        $total = 0;
        foreach ($digits as $index => $value) {
            $total += $value < ($digits[$index + 1] ?? 0) ? -$value : $value;
        }

        return $total;
    }
}
