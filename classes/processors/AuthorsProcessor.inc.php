<?php

/**
 * @file plugins/importexport/csv/classes/processors/AuthorsProcessor.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuthorsProcessor
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Process the authors data into the database.
 */

namespace PKP\Plugins\ImportExport\CSV\Classes\Processors;

use PKP\Plugins\ImportExport\CSV\Classes\CachedAttributes\CachedDaos;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\OrcidHandler;

class AuthorsProcessor
{
    /**
	 * Process data for Submission authors
	 *
	 * @param object $data
	 * @param string $contactEmail
	 * @param int $submissionId
	 * @param \Publication $publication
	 * @param int $userGroupId
	 * @param ?\Publication $basePublication
	 *
	 * @return void
	 */
	public static function process($data, $contactEmail, $submissionId, $publication, $userGroupId, $basePublication = null, $usernameUser = null)
    {
		if (empty($data->authors) && !is_null($basePublication)) {
            self::cloneAuthorsFromBasePublication($basePublication, $publication, $submissionId);
            return;
        }

		$authorDao = CachedDaos::getAuthorDao();
		$authorsString = self::splitAuthorEntries($data->authors);

        foreach ($authorsString as $index => $authorString) {
			$authorParts = self::parseAuthorSubfields($authorString);
            $givenName = $authorParts['givenName'];
            $familyName = $authorParts['familyName'];
            $emailAddress = $authorParts['emailAddress'];
            $orcid = $authorParts['orcid'];
            $affiliation = $authorParts['affiliation'];
            $biography = $authorParts['biography'];

			if (empty($emailAddress)) {
				$emailAddress = $contactEmail;
			}

            if ($usernameUser && self::csvAuthorMatchesUser($givenName, $familyName, $emailAddress, $usernameUser, $data->locale)) {
                continue;
            }

			/** @var \Author $author */
			$author = $authorDao->newDataObject();
			$author->setSubmissionId($submissionId);
			$author->setUserGroupId($userGroupId);
			$author->setGivenName($givenName, $data->locale);
			$author->setFamilyName($familyName, $data->locale);
			$author->setEmail($emailAddress);
            $author->setAffiliation($affiliation, $data->locale);
			$author->setData('publicationId', $publication->getId());

			if (!empty($biography)) {
				$author->setBiography($biography, $data->locale);
			}

			import('plugins.importexport.csv.classes.handlers.OrcidHandler');
			$normalizedOrcid = OrcidHandler::normalize($orcid);
            if (!empty($normalizedOrcid)) {
                $author->setOrcid($normalizedOrcid);
            }

			$authorDao->insertObject($author);

			if (!$index && is_null($usernameUser)) {
				$author->setPrimaryContact(true);
				$authorDao->updateObject($author);

                PublicationProcessor::updatePrimaryContactId($publication, $author->getId());
			}
		}
	}

    /**
     * Create an Author from a User and add as primary contact.
     *
     * @param \User $user
     * @param \Submission $submission
     * @param \Publication $publication
     * @param \Journal $journal
     * @param int $userGroupId
     *
     * @return int
     */
    public static function addAuthorFromUser($user, $submission, $publication, $journal, $userGroupId)
    {
        $authorDao = CachedDaos::getAuthorDao();
        $locale = $journal->getPrimaryLocale();

        /** @var \Author $author */
        $author = $authorDao->newDataObject();
        $author->setSubmissionId($submission->getId());
        $author->setUserGroupId($userGroupId);
        $author->setEmail($user->getEmail());
        $author->setGivenName($user->getGivenName($locale) ?: $user->getGivenName($user->getDefaultLocale()), $locale);
        $author->setFamilyName($user->getFamilyName($locale) ?: $user->getFamilyName($user->getDefaultLocale()), $locale);
        $author->setData('publicationId', $publication->getId());

        $authorId = $authorDao->insertObject($author);

        $author->setPrimaryContact(true);
        $authorDao->updateObject($author);

        PublicationProcessor::updatePrimaryContactId($publication, $authorId);

        return $authorId;
    }

    /**
     * Update locale-specific name data on the username-derived author.
     *
     * @param \User $user
     * @param \Publication $publication
     * @param string $locale
     *
     * @return void
     */
    public static function updateUsernameAuthorLocale($user, $publication, $locale)
    {
        $existingAuthors = $publication->getData('authors') ?: [];
        $userEmail = $user->getEmail();

        foreach ($existingAuthors as $author) {
            if (strcasecmp($author->getEmail(), $userEmail) === 0) {
                $givenName = $user->getGivenName($locale) ?: $user->getGivenName($user->getDefaultLocale());
                if ($givenName) {
                    $author->setGivenName($givenName, $locale);
                }

                $familyName = $user->getFamilyName($locale) ?: $user->getFamilyName($user->getDefaultLocale());
                if ($familyName) {
                    $author->setFamilyName($familyName, $locale);
                }

                CachedDaos::getAuthorDao()->updateObject($author);
                return;
            }
        }
    }

    /**
     * Check if a CSV author entry matches a User on givenName, familyName, and email.
     *
     * @param string $csvGivenName
     * @param string $csvFamilyName
     * @param string $csvEmail
     * @param \User $user
     * @param string $locale
     *
     * @return bool
     */
    private static function csvAuthorMatchesUser($csvGivenName, $csvFamilyName, $csvEmail, $user, $locale)
    {
        if (strcasecmp($csvEmail, $user->getEmail()) !== 0) {
            return false;
        }

        $userGivenName = $user->getGivenName($locale) ?: $user->getGivenName($user->getDefaultLocale()) ?: '';
        if (strcasecmp($csvGivenName, $userGivenName) !== 0) {
            return false;
        }

        $userFamilyName = $user->getFamilyName($locale) ?: $user->getFamilyName($user->getDefaultLocale()) ?: '';
        if (strcasecmp($csvFamilyName, $userFamilyName) !== 0) {
            return false;
        }

        return true;
    }

	/**
     * Clone authors from base publication to new versioned publication
	 *
	 * @param \Publication $basePublication
	 * @param \Publication $newPublication
	 * @param int $submissionId
	 *
	 * @return void
     */
    private static function cloneAuthorsFromBasePublication($basePublication, $newPublication, $submissionId)
    {
        $authors = $basePublication->getData('authors');
        if (empty($authors)) {
            return;
        }

		$authorDao = CachedDaos::getAuthorDao();
        foreach ($authors as $author) {
            $newAuthor = clone $author;
            $newAuthor->setData('id', null);
            $newAuthor->setData('publicationId', $newPublication->getId());
            $newAuthor->setSubmissionId($submissionId);

            $newAuthorId = $authorDao->insertObject($newAuthor);

            if ($author->getId() === $basePublication->getData('primaryContactId')) {
                PublicationProcessor::updatePrimaryContactId($newPublication, $newAuthorId);
            }
        }
    }

	/**
	 * Split the authors CSV cell into individual author entries.
	 *
	 * @param string $authors
	 *
	 * @return string[]
	 */
	public static function splitAuthorEntries($authors)
	{
		return self::splitRespectingQuotes($authors, ';');
	}

	/**
	 * Parse a single author CSV entry into subfields.
	 *
	 * Format: GivenName,FamilyName,Email,ORCiD,Affiliation,Biography
	 * Commas inside quotes stay in that field.
	 * Several institutions in Affiliation are separated by `|` and stored in the one affiliation field, divided by `;`.
	 *
	 * @param string $authorString
	 *
	 * @return array{givenName:string,familyName:string,emailAddress:string,orcid:string,affiliation:string,biography:string}
	 */
	public static function parseAuthorSubfields($authorString)
	{
		$authorParts = self::splitRespectingQuotes($authorString, ',', true);

		return [
			'givenName' => $authorParts[0] ?? '',
			'familyName' => $authorParts[1] ?? '',
			'emailAddress' => $authorParts[2] ?? '',
			'orcid' => $authorParts[3] ?? '',
			'affiliation' => self::joinAffiliations($authorParts[4] ?? ''),
			'biography' => $authorParts[5] ?? '',
		];
	}

	/**
	 * Keep several institutions in the single affiliation string.
	 * The CSV divides them with `|`; this version stores that divider as `;`.
	 *
	 * @param string $affiliation
	 *
	 * @return string
	 */
	private static function joinAffiliations($affiliation)
	{
		return str_replace('|', '; ', $affiliation);
	}

	/**
	 * Split a string by a delimiter while respecting double-quoted regions.
	 * Unlike str_getcsv, this handles quotes that appear mid-field (e.g., after
	 * preceding unquoted content), which is needed for the authors format where
	 * affiliations are quoted within a comma/semicolon-delimited author entry.
	 *
	 * @param string $input
	 * @param string $delimiter
	 *
	 * @return string[]
	 */
	private static function splitRespectingQuotes($input, $delimiter, $stripQuotes = false)
	{
		$parts = [];
		$current = '';
		$inQuotes = false;
		$len = strlen($input);

		for ($i = 0; $i < $len; $i++) {
			if ($input[$i] === '"') {
				$inQuotes = !$inQuotes;
				if (!$stripQuotes) {
					$current .= $input[$i];
				}
				continue;
			}

			if (!$inQuotes && $input[$i] === $delimiter) {
				$parts[] = trim($current);
				$current = '';
				continue;
			}

			$current .= $input[$i];
		}

		$parts[] = trim($current);

		return $parts;
	}

	/**
     * Process authors for multi-locale import (adds locale data to existing authors)
	 *
	 * @param object $data
	 * @param string $contactEmail
	 * @param int $submissionId
	 * @param \Publication $publication
	 * @param int $userGrouppId
	 *
	 * @return void
     */
    public static function processMultiLocale($data, $contactEmail, $submissionId, $publication, $userGroupId)
	{
        if (empty($data->authors)) {
            return; // No new author data to add
        }

        $authorsString = self::splitAuthorEntries($data->authors);
        /** @var Author[] */
        $existingAuthors = $publication->getData('authors');

        $parsedAuthors = [];
        foreach ($authorsString as $authorString) {
            $authorParts = self::parseAuthorSubfields($authorString);
            if (empty($authorParts['emailAddress'])) {
                $authorParts['emailAddress'] = $contactEmail;
            }
            $parsedAuthors[] = $authorParts;
        }
        $matchedAuthors = self::matchExistingAuthors($parsedAuthors, $existingAuthors ?: []);

        foreach ($parsedAuthors as $index => $authorParts) {
            $givenName = $authorParts['givenName'];
            $familyName = $authorParts['familyName'];
            $emailAddress = $authorParts['emailAddress'];
            $affiliation = $authorParts['affiliation'];
            $biography = $authorParts['biography'];

            $existingAuthor = $matchedAuthors[$index] ?? null;

            if ($existingAuthor) {
                $existingAuthor->setGivenName($givenName, $data->locale);
                $existingAuthor->setFamilyName($familyName, $data->locale);

                if ($affiliation) {
                    $existingAuthor->setAffiliation($affiliation, $data->locale);
                }

                if (!empty($biography)) {
                    $existingAuthor->setBiography($biography, $data->locale);
                }

				CachedDaos::getAuthorDao()->updateObject($existingAuthor);

                continue;
            }

			$authorDao = CachedDaos::getAuthorDao();

			/** @var \Author $author */
            $author = $authorDao->newDataObject();
            $author->setSubmissionId($submissionId);
            $author->setUserGroupId($userGroupId);
            $author->setGivenName($givenName, $data->locale);
            $author->setFamilyName($familyName, $data->locale);
            $author->setEmail($emailAddress);
            $author->setData('publicationId', $publication->getId());

            if ($affiliation) {
                $author->setAffiliation($affiliation, $data->locale);
            }

            if (!empty($biography)) {
                $author->setBiography($biography, $data->locale);
            }

			$authorDao->insertObject($author);
        }
    }

    /**
     * Pair each parsed CSV author with at most one existing author of the same email.
     * Authors without an email share the contact email, so an author whose name already matches
     * in any locale is claimed first, and the rest are paired in order.
     *
     * @return array existing author by CSV entry index; unmatched entries are left out
     */
    private static function matchExistingAuthors(array $parsedAuthors, iterable $existingAuthors): array
    {
        $unmatchedAuthors = is_array($existingAuthors) ? $existingAuthors : iterator_to_array($existingAuthors);
        $matches = [];

        foreach ([true, false] as $requireSameName) {
            foreach ($parsedAuthors as $index => $authorParts) {
                if (isset($matches[$index])) {
                    continue;
                }

                foreach ($unmatchedAuthors as $key => $author) {
                    if ($author->getEmail() !== $authorParts['emailAddress']) {
                        continue;
                    }
                    if ($requireSameName && !self::authorHasName($author, $authorParts['givenName'], $authorParts['familyName'])) {
                        continue;
                    }

                    $matches[$index] = $author;
                    unset($unmatchedAuthors[$key]);
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * Whether the author has this given and family name together in some locale, ignoring case.
     */
    private static function authorHasName($author, string $givenName, string $familyName): bool
    {
        if ($givenName === '' && $familyName === '') {
            return false;
        }

        $givenNames = $author->getGivenName(null) ?: [];
        $familyNames = $author->getFamilyName(null) ?: [];

        foreach (array_keys($givenNames + $familyNames) as $locale) {
            if (mb_strtolower($givenNames[$locale] ?? '') === mb_strtolower($givenName)
                && mb_strtolower($familyNames[$locale] ?? '') === mb_strtolower($familyName)) {
                return true;
            }
        }

        return false;
    }
}
