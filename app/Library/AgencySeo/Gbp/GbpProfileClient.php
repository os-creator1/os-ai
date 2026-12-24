<?php

namespace App\Library\AgencySeo\Gbp;

/**
 * The Business Profile calls the profile audit needs beyond the existing sync: the full profile (which the sync's read
 * mask deliberately leaves out), appointment links, photo counts, duplicate search and the supported profile writes.
 * `$location` is "locations/{id}"; `$parent` is "accounts/{a}/locations/{l}".
 */
interface GbpProfileClient
{
    /** Business Information v1 locations.get */
    public function profile(string $accessToken, string $location): array;

    /** Business Information v1 locations.patch with the given updateMask. Google may still hold the edit for review. */
    public function patch(string $accessToken, string $location, array $fields, string $updateMask): array;

    /** Place Actions v1: @return list<array{name: string, uri: string, placeActionType: string}> */
    public function actionLinks(string $accessToken, string $location): array;

    public function createActionLink(string $accessToken, string $location, string $uri): array;

    public function deleteActionLink(string $accessToken, string $name): void;

    /**
     * Business Information v1 attributes.list and locations.getAttributes: the yes/no attributes this location may set
     * and the names of those it has.
     *
     * @return array{available: list<array{name: string, label: string}>, set: list<string>, values?: array<string, bool>}
     */
    public function attributes(string $accessToken, string $location): array;

    /** My Business v4 media.list: @return array{count: int, newest: ?string, categories?: list<string>} */
    public function media(string $accessToken, string $parent): array;

    /** Business Information v1 categories.list: the resource name ("categories/gcid:…") for an exact display name. */
    public function category(string $accessToken, string $displayName, string $regionCode): ?string;

    /**
     * Business Information v1 locations.updateAttributes, yes/no attributes only. Only the named ones change.
     *
     * @param  array<string, bool>  $values  attribute resource name => value
     */
    public function updateAttributes(string $accessToken, string $location, array $values): void;

    /** Place Actions v1 patch of the link's address. */
    public function updateActionLink(string $accessToken, string $name, string $uri): void;

    /** The overall rating and review count from v4 reviews.list. @return array{count: ?int, average: ?float} */
    public function reviewSummary(string $accessToken, string $parent): array;

    /** Business Information v1 googleLocations.search: listings Google has that resemble this business. */
    public function similar(string $accessToken, string $query): array;
}
