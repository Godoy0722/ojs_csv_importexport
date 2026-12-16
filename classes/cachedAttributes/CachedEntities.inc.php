<?php

/**
 * @file plugins/importexport/csv/classes/cachedAttributes/CachedEntities.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CachedEntities
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief This class is responsible for retrieving cached entities such as
 * journals, user groups, genres, categories, sections, and issues.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes;

use Illuminate\Database\Capsule\Manager as Capsule;
use PKP\Plugins\ImportExport\CSV\Classes\Validations\InvalidRowValidations;

class CachedEntities
{
    /** @var \Journal[] */
    static array $journals = [];

    /** @var int[] */
    static array $userGroupIds = [];

    /** @var \UserGroup[] */
    static array $userGroups = [];

    /** @var int[] */
    static array $genreIds = [];

    /** @var \Category[] */
    static array $categories = [];

    /** @var \Section[] */
    static array $sections = [];

    /** @var \Issue[] */
    static array $issues = [];

    /** @var \User[] */
    static array $users = [];

    /** @var \SubscriptionType[] */
    static array $subscriptionTypes = [];

    /** @var array<int, array<string, bool>> */
    static array $existingDoisByJournal = [];

    /**
     * Retrieves a cached Journal by its path. Returns null if an error occurs.
     *
     * @return \Journal|null
     */
    static function getCachedJournal(string $journalPath)
    {
        $journalDao = CachedDaos::getJournalDao();

        return self::$journals[$journalPath] ?? self::$journals[$journalPath] = $journalDao->getByPath($journalPath);
    }

    /**
     * Retrieves a cached userGroup ID by journalId. Returns null if an error occurs.
	 *
	 * @return int|null
     */
    static function getCachedUserGroupId(string $journalPath, int $journalId)
    {
		$userGroupDao = CachedDaos::getUserGroupDao();
		$userGroup = $userGroupDao->getDefaultByRoleId($journalId, ROLE_ID_AUTHOR);

        return self::$userGroupIds[$journalPath] ?? self::$userGroupIds[$journalPath] = $userGroup->getId();
    }

	/**
	 * Retrieves a cached User by email. Returns null if an error occurs.
	 *
	 * @return \User|null
	 */
    static function getCachedUserByEmail(string $email)
    {
		$userDao = CachedDaos::getUserDao();
		$user = $userDao->getUserByEmail($email);

		return self::$users[$email] ?? self::$users[$email] = $user;
    }

	/**
	 * Retrieves a cached User by username. Returns null if an error occurs.
	 *
	 * @return \User|null
	 */
    static function getCachedUserByUsername(string $username, $strict = false)
    {
		$userDao = CachedDaos::getUserDao();
		$user = $userDao->getByUsername($username);

        if ($strict && !$user) {
            return null;
        }

		return self::$users[$username] ?? self::$users[$username] = $user;
    }

	/**
	 * Retrieves a cached UserGroup by journalId. Returns null if an error occurs.
	 *
	 * @return \UserGroup[]
	 */
    static function getCachedUserGroupsByJournalId(int $journalId): array
    {
		$userGroupDao = CachedDaos::getUserGroupDao();
		$userGroups = $userGroupDao->getByContextId($journalId)->toArray();

		return self::$userGroups[$journalId] ?? self::$userGroups[$journalId] = $userGroups;
    }

	/**
	 * Retrieves a cached UserGroup by name and journalId. Returns null if an error occurs.
	 *
	 * @return \UserGroup|null
	 */
    static function getCachedUserGroupByName(string $name, int $journalId, string $locale)
    {
        $userGroups = self::getCachedUserGroupsByJournalId($journalId);

        foreach ($userGroups as $userGroup) {
            if (mb_strtolower($userGroup->getName($locale)) === mb_strtolower($name)) {
                return $userGroup;
            }
        }

        return null;
    }

    /**
     * Retrieves a cached genre ID by genreName and journalId. Returns null if an error occurs.
	 *
	 * @return int|null
     */
    static function getCachedGenreId(string $genreName, int $journalId)
    {
		$genreDao = CachedDaos::getGenreDao();
		$genre = $genreDao->getByKey($genreName, $journalId);

		return self::$genreIds[$genreName] ?? self::$genreIds[$genreName] = $genre->getId();
    }

    /**
     * Retrieves a cached Category by categoryName and journalId. Returns null if an error occurs.
	 *
	 * @return \Category|null
     */
    static function getCachedCategory(string $categoryName, int $journalId)
    {
		$categoryDao = CachedDaos::getCategoryDao();
		$category = $categoryDao->getByPath($categoryName, $journalId);

		return self::$categories[$categoryName] ?? self::$categories[$categoryName] = $category;
    }

    /**
     * Retrieves a cached Issue by issue data and journalId. Returns null if an error occurs.
	 *
	 * @return \Issue|null
     */
    static function getCachedIssue(object $data, int $journalId)
    {
		$cacheKeyParts = [];
		if (!empty($data->issueTitle)) $cacheKeyParts[] = "title:" . $data->issueTitle;
		if (!empty($data->issueVolume)) $cacheKeyParts[] = "vol:" . $data->issueVolume;
		if (!empty($data->issueNumber)) $cacheKeyParts[] = "num:" . $data->issueNumber;
		if (!empty($data->issueYear)) $cacheKeyParts[] = "year:" . $data->issueYear;

		$customIssueDescription = implode('_', $cacheKeyParts);

		if (isset(self::$issues[$customIssueDescription])) {
			return self::$issues[$customIssueDescription];
		}

		self::$issues[$customIssueDescription] = CachedDaos::getIssueDao()->getIssuesByIdentification(
			$journalId,
			!empty($data->issueVolume) ? $data->issueVolume : null,
			!empty($data->issueNumber) ? $data->issueNumber : null,
			!empty($data->issueYear) ? $data->issueYear : null,
			!empty($data->issueTitle) ? [$data->issueTitle] : []
		)->toArray()[0] ?? null;

		return self::$issues[$customIssueDescription];
    }

    /**
     * The issue with this id. An instance already cached for it is reused, so every row
     * edits the same object and none of them saves an outdated copy.
     *
     * @return \Issue|null
     */
    static function getCachedIssueById(int $issueId, int $journalId)
    {
        foreach (self::$issues as $issue) {
            if ($issue && (int) $issue->getId() === $issueId) {
                return $issue;
            }
        }

        $issue = CachedDaos::getIssueDao()->getById($issueId, $journalId);
        if ($issue) {
            self::$issues["id:{$issueId}"] = $issue;
        }

        return $issue;
    }

    /**
     * Retrieves a Section of the journal matching the fields the CSV row provides.
     * A row may carry the title, the abbreviation, or both; whichever it carries has to match.
     * When more than one section matches, the one with the lowest ID wins.
     *
     * @return \Section|null
     */
    static function getCachedSection(string $sectionTitle, string $sectionAbbrev, string $locale, int $journalId)
    {
        $sectionTitle = trim($sectionTitle);
        $sectionAbbrev = mb_strtoupper(trim($sectionAbbrev));

        if ($sectionTitle === '' && $sectionAbbrev === '') {
            return null;
        }

        $customSectionKey = $sectionTitle . '_' . $sectionAbbrev;

        if (isset(self::$sections[$customSectionKey])) {
            return self::$sections[$customSectionKey];
        }

        $sections = CachedDaos::getSectionDao()->getByContextId($journalId)->toArray();
        usort($sections, function ($a, $b) {
            return $a->getId() <=> $b->getId();
        });

        foreach ($sections as $section) {
            $existingTitle = self::_getLocalizedSettingValue($section->getTitle($locale), $locale);
            $existingAbbrev = mb_strtoupper(self::_getLocalizedSettingValue($section->getAbbrev($locale), $locale));
            $titleMatches = $sectionTitle === '' || $existingTitle === $sectionTitle;
            $abbrevMatches = $sectionAbbrev === '' || $existingAbbrev === $sectionAbbrev;

            if ($titleMatches && $abbrevMatches) {
                return self::$sections[$customSectionKey] = $section;
            }
        }

        return null;
    }

    /**
     * Retrieves the section a row in another locale translates: one whose abbreviation, in any of its locales,
     * is the row's and that has no title in the row's locale yet. The lowest ID wins.
     *
     * @return \Section|null
     */
    static function getCachedSectionToTranslate(string $sectionAbbrev, string $locale, int $journalId)
    {
        $sectionAbbrev = mb_strtoupper(trim($sectionAbbrev));

        if ($sectionAbbrev === '') {
            return null;
        }

        $sections = CachedDaos::getSectionDao()->getByContextId($journalId)->toArray();
        usort($sections, function ($a, $b) {
            return $a->getId() <=> $b->getId();
        });

        foreach ($sections as $section) {
            if (trim((string) $section->getTitle($locale)) !== '') {
                continue;
            }

            foreach (array_keys((array) $section->getTitle(null)) as $sectionLocale) {
                if (mb_strtoupper(trim((string) $section->getAbbrev($sectionLocale))) === $sectionAbbrev) {
                    return $section;
                }
            }
        }

        return null;
    }

	/**
     * Retrieves a cached Section by journalId and sectionId, sectionAbbrev, and journalId. Returns null if an error occurs.
	 *
	 * @param int $baseSectionId
	 * @param int $journalId
	 * @param string $locale
	 *
	 * @return \Section|null
     */
    static function getCachedSectionById($baseSectionId, $journalId, $locale)
    {
        $existingSection = null;
        foreach (self::$sections as $section) {
            if ($section instanceof \Section && $section->getId() === $baseSectionId) {
                $existingSection = $section;
                break;
            }
        }

        if ($existingSection) {
            return $existingSection;
        }

        $section = CachedDaos::getSectionDao()->getById($baseSectionId, $journalId);
        $sectionTitle = self::_getLocalizedSettingValue($section->getTitle($locale), $locale);
        $sectionAbbrev = mb_strtoupper(self::_getLocalizedSettingValue($section->getAbbrev($locale), $locale));

        $customSectionKey = $sectionTitle . '_' . $sectionAbbrev;
        self::$sections[$customSectionKey] = $section;

        return $section;
    }

    /**
     * @param mixed $value
     * @param string $locale
     * @return string
     */
    private static function _getLocalizedSettingValue($value, $locale)
    {
        if (is_array($value)) {
            return trim((string) ($value[$locale] ?? reset($value) ?? ''));
        }

        return trim((string) $value);
    }

		/**
		 * Retrieves a cached SubscriptionType by subscriptionType and journalId. Returns null if an error occurs.
		 *
		 * @param string $subscriptionType
		 * @param int $journalId
		 * @return \SubscriptionType|null
		 */
		static function getCachedSubscriptionType(string $subscriptionType, int $journalId)
		{
			$subscriptionTypeDao = CachedDaos::getSubscriptionTypeDao();
			$subscriptionType = $subscriptionTypeDao->getById((int) $subscriptionType, $journalId);

			return self::$subscriptionTypes[$subscriptionType] ?? self::$subscriptionTypes[$subscriptionType] = $subscriptionType;
		}

    /**
     * Publication DOIs already stored for the journal, keyed by the normalized DOI URL.
     *
     * @return array<string, bool>
     */
    static function getExistingDois(int $journalId): array
    {
        if (isset(self::$existingDoisByJournal[$journalId])) {
            return self::$existingDoisByJournal[$journalId];
        }

        $values = Capsule::table('publication_settings as ps')
            ->join('publications as p', 'p.publication_id', '=', 'ps.publication_id')
            ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->where('s.context_id', $journalId)
            ->where('ps.setting_name', 'pub-id::doi')
            ->pluck('ps.setting_value');

        $map = [];
        foreach ($values as $doi) {
            $normalized = InvalidRowValidations::normalizeVorDoi((string) $doi);
            if ($normalized !== null) {
                $map[$normalized] = true;
            }
        }

        return self::$existingDoisByJournal[$journalId] = $map;
    }

    /**
     * Reset all cached entities (used after dry-mode rollbacks).
     */
    static function reset()
    {
        self::$journals = [];
        self::$userGroupIds = [];
        self::$userGroups = [];
        self::$genreIds = [];
        self::$categories = [];
        self::$sections = [];
        self::$issues = [];
        self::$users = [];
        self::$subscriptionTypes = [];
        self::$existingDoisByJournal = [];
    }
}
