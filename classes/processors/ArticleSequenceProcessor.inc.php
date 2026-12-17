<?php

/**
 * @file plugins/importexport/csv/classes/processors/ArticleSequenceProcessor.inc.php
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

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

use Illuminate\Database\Capsule\Manager as Capsule;
use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;

class ArticleSequenceProcessor
{
    const ROMAN_NUMERAL = '/^m{0,3}(cm|cd|d?c{0,3})(xc|xl|l?x{0,3})(ix|iv|v?i{0,3})$/i';

    const ROMAN_RANK = 0;
    const LETTER_RANK = 1;
    const NUMBER_RANK = 2;
    const NO_PAGE_RANK = 3;

    /**
     * Reorder every article of each issue that received rows. Articles without pages keep their
     * current order, with the existing ones first and the imported ones after them in CSV row order.
     *
     * @param array $importedPublicationIds issueId => [publicationId => true], in CSV row order
     */
    public static function apply($importedPublicationIds)
    {
        import('plugins.importexport.csv.classes.processors.PublicationProcessor');
        $publicationDao = CachedDaos::getPublicationDao();

        foreach ($importedPublicationIds as $issueId => $publicationIdsInCsvOrder) {
            $csvPositions = array_flip(array_keys($publicationIdsInCsvOrder));
            $currentOrderKey = function ($publication) use ($csvPositions) {
                return isset($csvPositions[$publication->getId()])
                    ? [1, $csvPositions[$publication->getId()], 0]
                    : [0, $publication->getData('seq'), $publication->getId()];
            };

            $publications = [];
            $publicationIds = Capsule::table('publication_settings')
                ->where('setting_name', 'issueId')
                ->where('setting_value', (string) $issueId)
                ->pluck('publication_id');
            foreach ($publicationIds as $publicationId) {
                $publications[$publicationId] = $publicationDao->getById($publicationId);
            }
            uasort($publications, function ($a, $b) use ($currentOrderKey) {
                return $currentOrderKey($a) <=> $currentOrderKey($b);
            });

            $pagesByPublication = array_map(function ($publication) {
                return (string) $publication->getData('pages');
            }, $publications);
            foreach (self::sort($pagesByPublication) as $index => $publicationId) {
                PublicationProcessor::updatePublicationAttribute($publications[$publicationId], 'seq', $index + 1);
            }
        }
    }

    /**
     * Sort by start page, then end page, then the given order. Pages are stored as "start-end" or "start".
     *
     * @param array $pagesByPublication publicationId => pages, in their order before sorting
     *
     * @return int[] Publication ids in table of contents order
     */
    public static function sort($pagesByPublication)
    {
        $pageRanges = array_map(function ($pages) {
            list($startPage, $endPage) = array_map('trim', array_pad(explode('-', $pages, 2), 2, ''));
            return [$startPage, $endPage === '' ? $startPage : $endPage];
        }, $pagesByPublication);
        $singleLettersAreLetters = self::_hasSingleLetterPageOutsideRomanNumerals($pageRanges);

        $sortKeys = [];
        $position = 0;
        foreach ($pageRanges as $publicationId => list($startPage, $endPage)) {
            $sortKeys[$publicationId] = [
                self::_pageKey($startPage, $singleLettersAreLetters),
                self::_pageKey($endPage, $singleLettersAreLetters),
                $position++,
            ];
        }

        uasort($sortKeys, function ($a, $b) {
            return self::_comparePageKeys($a[0], $b[0])
                ?: self::_comparePageKeys($a[1], $b[1])
                ?: $a[2] <=> $b[2];
        });

        return array_keys($sortKeys);
    }

    /**
     * A single letter such as "c" or "i" is both a letter and a roman numeral. It is read as a
     * letter when the issue also has pages lettered with one letter that is not a roman numeral.
     *
     * @param array $pageRanges
     *
     * @return bool
     */
    private static function _hasSingleLetterPageOutsideRomanNumerals($pageRanges)
    {
        foreach (array_merge(...array_values($pageRanges)) as $page) {
            if (preg_match('/^\pL$/u', $page) && !preg_match(self::ROMAN_NUMERAL, $page)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $page
     * @param bool $singleLettersAreLetters
     *
     * @return array Rank of the kind of page number, and the value to compare within it
     */
    private static function _pageKey($page, $singleLettersAreLetters)
    {
        if ($page === '') {
            return [self::NO_PAGE_RANK, ''];
        }
        if (ctype_digit($page[0])) {
            return [self::NUMBER_RANK, $page];
        }
        if (preg_match(self::ROMAN_NUMERAL, $page) && !($singleLettersAreLetters && mb_strlen($page) === 1)) {
            return [self::ROMAN_RANK, self::_romanToInt($page)];
        }

        return [self::LETTER_RANK, $page];
    }

    /**
     * @param array $a
     * @param array $b
     *
     * @return int
     */
    private static function _comparePageKeys($a, $b)
    {
        if ($a[0] !== $b[0]) {
            return $a[0] <=> $b[0];
        }

        return is_int($a[1]) ? $a[1] <=> $b[1] : strnatcasecmp($a[1], $b[1]);
    }

    /**
     * @param string $roman
     *
     * @return int
     */
    private static function _romanToInt($roman)
    {
        $values = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100, 'd' => 500, 'm' => 1000];
        $digits = array_map(function ($digit) use ($values) {
            return $values[$digit];
        }, str_split(strtolower($roman)));

        $total = 0;
        foreach ($digits as $index => $value) {
            $total += $value < ($digits[$index + 1] ?? 0) ? -$value : $value;
        }

        return $total;
    }
}
