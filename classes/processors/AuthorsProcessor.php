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

namespace APP\plugins\importexport\csv\classes\processors;

use APP\author\Author;
use APP\facades\Repo;
use APP\journal\Journal;
use APP\plugins\importexport\csv\classes\handlers\OrcidHandler;
use APP\publication\Publication;
use PKP\user\User;

class AuthorsProcessor
{
	public static function process(
        object $data,
        string $contactEmail,
        int $submissionId,
        Publication $publication,
        int $userGroupId,
        ?Publication $basePublication = null,
        ?User $usernameUser = null
    ) {
        if (empty($data->authors) && !is_null($basePublication)) {
            static::cloneAuthorsFromBasePublication($basePublication, $publication, $submissionId);
            return;
        }

		$authorsString = static::splitAuthorEntries($data->authors);

        foreach ($authorsString as $index => $authorString) {
			$authorParts = static::parseAuthorSubfields($authorString);
			$givenName = $authorParts['givenName'];
            $familyName = $authorParts['familyName'];
            $emailAddress = $authorParts['emailAddress'];
            $orcid = $authorParts['orcid'];
            $affiliation = $authorParts['affiliation'];
            $biography = $authorParts['biography'];

			if (empty($emailAddress)) {
				$emailAddress = $contactEmail;
			}

            if ($usernameUser && static::csvAuthorMatchesUser($givenName, $familyName, $emailAddress, $usernameUser, $data->locale)) {
                continue;
            }

            $author = Repo::author()->newDataObject();

            $author->setSubmissionId($submissionId);
            $author->setUserGroupId($userGroupId);
            $author->setGivenName($givenName, $data->locale);
            $author->setFamilyName($familyName, $data->locale);
            $author->setEmail($emailAddress);
            $author->setAffiliation($affiliation, $data->locale);
            $author->setData('publicationId', $publication->getId());

            $normalizedOrcid = OrcidHandler::normalize($orcid);
            if (!empty($normalizedOrcid)) {
                $author->setOrcid($normalizedOrcid);
            }

            if (!empty($biography)) {
                $author->setBiography($biography, $data->locale);
            }

            $authorId = Repo::author()->add($author);

			if ($index === 0 && is_null($usernameUser)) {
                Repo::author()->edit($author, ['primaryContact' => true]);
                PublicationProcessor::updatePrimaryContactId($publication, $authorId);
			}
		}
	}

    public static function addAuthorFromUser(
        User $user,
        \APP\submission\Submission $submission,
        Publication $publication,
        Journal $journal,
        int $userGroupId
    ): int {
        $locale = $journal->getPrimaryLocale();

        $author = Repo::author()->newDataObject();
        $author->setSubmissionId($submission->getId());
        $author->setUserGroupId($userGroupId);
        $author->setEmail($user->getEmail());
        $author->setGivenName($user->getGivenName($locale) ?: $user->getGivenName($user->getDefaultLocale()), $locale);
        $author->setFamilyName($user->getFamilyName($locale) ?: $user->getFamilyName($user->getDefaultLocale()), $locale);
        $author->setData('publicationId', $publication->getId());

        $authorId = Repo::author()->add($author);

        Repo::author()->edit($author, ['primaryContact' => true]);
        PublicationProcessor::updatePrimaryContactId($publication, $authorId);

        return $authorId;
    }

    public static function updateUsernameAuthorLocale(User $user, Publication $publication, string $locale): void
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

                Repo::author()->dao->update($author);
                return;
            }
        }
    }

    private static function csvAuthorMatchesUser(
        string $csvGivenName,
        string $csvFamilyName,
        string $csvEmail,
        User $user,
        string $locale
    ): bool {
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
     */
    private static function cloneAuthorsFromBasePublication(
        Publication $basePublication,
        Publication $newPublication,
        int $submissionId
    ): void
    {
        $authors = $basePublication->getData('authors') ?: [];
        if (empty($authors)) {
            return;
        }

        foreach ($authors as $author) {
            $newAuthor = clone $author;
            $newAuthor->setData('id', null);
            $newAuthor->setData('publicationId', $newPublication->getId());
            $newAuthor->setSubmissionId($submissionId);
            $newAuthorId = Repo::author()->add($newAuthor);

            if ($author->getId() === $basePublication->getData('primaryContactId')) {
                PublicationProcessor::updatePrimaryContactId($newPublication, $newAuthorId);
            }
        }
    }

    /**
     * Process authors for multi-locale import (adds locale data to existing authors)
     */
    public static function processMultiLocale(
        object $data,
        string $contactEmail,
        int $submissionId,
        Publication $publication,
        int $userGroupId
    ): void {
        if (empty($data->authors)) {
            return;
        }

        $authorsString = static::splitAuthorEntries($data->authors);
        $existingAuthors = $publication->getData('authors');

        $parsedAuthors = [];
        foreach ($authorsString as $authorString) {
            $authorParts = static::parseAuthorSubfields($authorString);
            if (empty($authorParts['emailAddress'])) {
                $authorParts['emailAddress'] = $contactEmail;
            }
            $parsedAuthors[] = $authorParts;
        }
        $matchedAuthors = static::matchExistingAuthors($parsedAuthors, $existingAuthors ?: []);

        foreach ($parsedAuthors as $index => $authorParts) {
            $givenName = $authorParts['givenName'];
            $familyName = $authorParts['familyName'];
            $emailAddress = $authorParts['emailAddress'];
            $orcid = $authorParts['orcid'];
            $affiliation = $authorParts['affiliation'];
            $biography = $authorParts['biography'];

            $existingAuthor = $matchedAuthors[$index] ?? null;

            if ($existingAuthor) {
                $existingAuthor->setGivenName($givenName, $data->locale);
                $existingAuthor->setFamilyName($familyName, $data->locale);

                if ($affiliation) {
                    $existingAuthor->setAffiliation($affiliation, $data->locale);
                }

                $normalizedOrcid = OrcidHandler::normalize($orcid);
                if (!empty($normalizedOrcid)) {
                    $existingAuthor->setOrcid($normalizedOrcid);
                }

                if (!empty($biography)) {
                    $existingAuthor->setBiography($biography, $data->locale);
                }

                Repo::author()->dao->update($existingAuthor);
            } else {
                $author = static::addNewAuthor(
                    $submissionId,
                    $userGroupId,
                    $publication->getId(),
                    $givenName,
                    $familyName,
                    $emailAddress,
                    $affiliation,
                    $orcid,
                    $biography,
                    $data
                );

                Repo::author()->add($author);
            }
        }
    }

    /**
     * Pair each parsed CSV author with at most one existing author of the same email.
     * Authors without an email share the contact email, so an author whose name already matches
     * in any locale is claimed first, and the rest are paired in order.
     *
     * @return array<int,object> existing author by CSV entry index; unmatched entries are left out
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
                    if ($requireSameName && !static::authorHasName($author, $authorParts['givenName'], $authorParts['familyName'])) {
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
    private static function authorHasName(object $author, string $givenName, string $familyName): bool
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

    /**
     * Split the authors cell into entries. A semicolon inside quotes stays in that entry.
     *
     * @return string[]
     */
    public static function splitAuthorEntries(string $authors): array
    {
        return static::splitRespectingQuotes($authors, ';', false);
    }

    /**
     * Parse a single author CSV entry into subfields.
     *
     * Format: GivenName,FamilyName,Email,ORCiD,Affiliation,Biography
     * Commas inside quotes stay in that field.
     * Several institutions in Affiliation are separated by `|` and stored in the one affiliation field, divided by `;`.
     *
     * @return array{givenName:string,familyName:string,emailAddress:string,orcid:string,affiliation:string,biography:string}
     */
    public static function parseAuthorSubfields(string $authorString): array
    {
        $authorParts = static::splitRespectingQuotes($authorString, ',', true);

        return [
            'givenName' => $authorParts[0] ?? '',
            'familyName' => $authorParts[1] ?? '',
            'emailAddress' => $authorParts[2] ?? '',
            'orcid' => $authorParts[3] ?? '',
            'affiliation' => static::joinAffiliations($authorParts[4] ?? ''),
            'biography' => $authorParts[5] ?? '',
        ];
    }

    /**
     * Keep several institutions in the single affiliation string.
     * The CSV divides them with `|`; this version stores that divider as `;`.
     */
    private static function joinAffiliations(string $affiliation): string
    {
        return str_replace('|', '; ', $affiliation);
    }

    /**
     * Split on a delimiter without breaking quoted regions.
     * Quotes may start mid-field, which str_getcsv does not handle for this author format.
     *
     * @return string[]
     */
    private static function splitRespectingQuotes(string $input, string $delimiter, bool $stripQuotes = false): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $length = strlen($input);

        for ($i = 0; $i < $length; $i++) {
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

    private static function addNewAuthor(
        int $submissionId,
        int $userGroupId,
        int $publicationId,
        string $givenName,
        string $familyName,
        string $emailAddress,
        ?string $affiliation,
        string $orcid,
        string $biography,
        object $data
    ): Author {
        $author = Repo::author()->newDataObject();
        $author->setSubmissionId($submissionId);
        $author->setUserGroupId($userGroupId);
        $author->setGivenName($givenName, $data->locale);
        $author->setFamilyName($familyName, $data->locale);
        $author->setEmail($emailAddress);
        $author->setData('publicationId', $publicationId);

        if ($affiliation) {
            $author->setAffiliation($affiliation, $data->locale);
        }

        $normalizedOrcid = OrcidHandler::normalize($orcid);
        if (!empty($normalizedOrcid)) {
            $author->setOrcid($normalizedOrcid);
        }

        if (!empty($biography)) {
            $author->setBiography($biography, $data->locale);
        }

        return $author;
    }
}
