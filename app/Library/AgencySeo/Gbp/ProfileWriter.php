<?php

namespace App\Library\AgencySeo\Gbp;

use App\Enums\GoogleBusinessProfile\GoogleOperationType;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\ChangeNotices;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\Notifications;
use Illuminate\Support\Facades\Log;

/**
 * Sends ONE approved profile change to Google, then reads it back. Nothing is sent when the field no longer holds what
 * the person saw when they approved it. Google may hold an edit for review: then the task stays "scheduled" until the
 * new value is seen.
 */
final class ProfileWriter
{
    public function __construct(private readonly GbpProfileClient $client, private readonly ProfileAudit $audit) {}

    public static function enabled(): bool
    {
        return (bool) config('agency_seo.gbp_writes.enabled');
    }

    /** @return array{status: TaskStatus, message: string, rollback?: array<string, mixed>} */
    public function apply(AgencySeoTask $task, Business $business): array
    {
        if (! self::enabled()) {
            return ['status' => TaskStatus::Blocked, 'retry' => true, 'message' => 'Approved. Google profile editing is switched off on this server (AGENCY_SEO_GBP_WRITES_ENABLED), so nothing was sent.'];
        }
        if (! array_key_exists('value', (array) $task->payload)) {
            throw new ExecutionRefused('The details of this change have expired. Prepare it again.');
        }
        $result = $this->within($task, $business, GoogleOperationType::GbpProfileUpdated, fn (string $token, string $location) => $this->send($task, $token, $location));
        app(ChangeRequests::class)->applied($task, $business);
        ChangeNotices::record((int) $task->agency_workspace_id, (int) $business->id, 'task:'.$task->uid.':'.now()->timestamp, (string) $task->title);
        $this->tellOwner($business, 'changed');

        return $result;
    }

    /** Google's third-party policy: the business is told of every change made to its profile. */
    private function tellOwner(Business $business, string $verb): void
    {
        if ($business->customer_id !== null) {
            Notifications::create(['user_id' => $business->customer_id, 'notification_for' => 'customer', 'notification_type' => 'google_business_profile',
                'message' => 'Your Google Business Profile for '.mb_substr((string) $business->name, 0, 120).' was '.$verb.' through MotionGrove.', 'mark_read' => 0]);
        }
    }

    private function send(AgencySeoTask $task, string $token, string $location): array
    {
        $field = $task->payload['field'];
        $value = $field === 'gbp_description' && $task->edited ? (string) $task->proposed_value['v'] : $task->payload['value'];

        try {
            if ($field === 'attributes') {
                return $this->sendAttributes($task, $token, $location, (array) $value);
            }
            if ($field === 'appointment') {
                $existing = array_values(array_filter($this->client->actionLinks($token, $location), fn ($l) => ($l['placeActionType'] ?? '') === 'APPOINTMENT'));
                if ($existing) {
                    // An earlier attempt of this task sent it and lost the answer.
                    if (($task->rollback['sending'] ?? false) && ($existing[0]['uri'] ?? null) === $value) {
                        return $this->result($task, $token, $location, $value, ['link' => $existing[0]['name'] ?? null]);
                    }
                    // A requested replacement of the link the person saw.
                    $expected = $task->payload['expected_link'] ?? null;
                    if ($expected !== null && ($existing[0]['uri'] ?? null) === $expected && isset($existing[0]['name'])) {
                        $task->update(['rollback' => ['link' => $existing[0]['name'], 'before' => $expected]]);
                        $this->client->updateActionLink($token, $existing[0]['name'], (string) $value);

                        return $this->result($task, $token, $location, $value, ['link' => $existing[0]['name'], 'before' => $expected]);
                    }
                    throw new ExecutionRefused('The profile already has a booking link now. Nothing was changed.');
                }
                $task->update(['rollback' => ['sending' => true]]);
                $link = $this->client->createActionLink($token, $location, (string) $value);

                return $this->result($task, $token, $location, $value, ['link' => $link['name'] ?? null]);
            }

            $profile = $this->client->profile($token, $location);
            $before = $this->read($profile, $field);
            $sent = $task->rollback ?? [];
            if (array_key_exists('before', $sent) && $this->matches($token, $location, $field, $value)) {
                // An earlier attempt of this task changed it and lost the answer.
                return ['status' => TaskStatus::Verified, 'message' => 'Updated on Google and confirmed by reading it back.', 'rollback' => ['before' => $sent['before']]];
            }
            if (ProfilePlanner::fingerprint($before) !== $task->payload['expected']) {
                throw new ExecutionRefused('This was changed on Google after you approved it, so it was not overwritten. It will be re-checked.');
            }
            [$fields, $mask] = $this->write($token, $profile, $field, $value);
            // Recorded before sending: whatever happens to the answer, the previous value is known.
            $task->update(['rollback' => ['before' => $before]]);
            $this->client->patch($token, $location, $fields, $mask);

            return $this->result($task, $token, $location, $value, ['before' => $before]);
        } catch (GbpProfileError $e) {
            if ($e->permanent) {
                throw new ExecutionRefused($e->getMessage());
            }
            throw $e;
        }
    }

    /** Is the approved value visible on Google now? */
    public function live(AgencySeoTask $task, Business $business): bool
    {
        $value = $task->payload['field'] === 'gbp_description' && $task->edited ? (string) $task->proposed_value['v'] : $task->payload['value'];

        return $this->within($task, $business, GoogleOperationType::GbpProfileRead, fn (string $token, string $location) => $this->matches($token, $location, $task->payload['field'], $value));
    }

    public function rollback(AgencySeoTask $task, Business $business): string
    {
        if (! self::enabled()) {
            throw new ExecutionRefused('Google profile editing is switched off on this server.');
        }
        $message = $this->within($task, $business, GoogleOperationType::GbpProfileUpdated, fn (string $token, string $location) => $this->undo($task, $token, $location));
        $task->forceFill(['executed_at' => now()])->save(); // so the next read knows this change was ours
        ChangeNotices::record((int) $task->agency_workspace_id, (int) $business->id, 'undo:'.$task->uid.':'.now()->timestamp, 'Changed back: '.$task->title);
        $this->tellOwner($business, 'changed back');

        return $message;
    }

    private function undo(AgencySeoTask $task, string $token, string $location): string
    {
        $undo = $task->rollback ?? [];
        $field = $task->payload['field'];
        try {
            if ($field === 'attributes') {
                $this->client->updateAttributes($token, $location, array_map('boolval', (array) ($undo['before'] ?? [])));

                return 'The earlier attribute values were sent back to Google.';
            }
            if ($field === 'appointment' && isset($undo['before'])) {
                $this->client->updateActionLink($token, (string) $undo['link'], (string) $undo['before']);

                return 'The previous booking link was put back.';
            }
            if ($field === 'appointment') {
                $this->client->deleteActionLink($token, (string) ($undo['link'] ?? ''));

                return 'The booking link was removed from Google.';
            }
            $before = $undo['before'] ?? null;
            [$key, $mask] = $this->shape($field);
            // An empty value clears the field: that is how the profile was before.
            $this->client->patch($token, $location, [$key => match (true) {
                $field === 'gbp_description' => $before === null ? new \stdClass : ['description' => $before],
                $before !== null => $before,
                in_array($field, ['services', 'service_descriptions'], true) => [],
                $field === 'websiteUri' => '',
                default => new \stdClass,
            }], $mask);
        } catch (GbpProfileError $e) {
            throw new ExecutionRefused($e->getMessage());
        }

        return 'The previous value was sent back to Google.';
    }

    /** Every existing service is kept; the named free-form ones get their text, and missing ones are added. */
    private function described(array $profile, array $wanted): array
    {
        $items = array_values((array) ($profile['serviceItems'] ?? []));
        foreach ($wanted as $row) {
            foreach ($items as $i => $item) {
                if (mb_strtolower((string) ($item['freeFormServiceItem']['label']['displayName'] ?? '')) === mb_strtolower($row['name'])) {
                    $items[$i]['freeFormServiceItem']['label']['description'] = $row['description'];

                    continue 2;
                }
            }
            $items[] = ['freeFormServiceItem' => ['category' => $profile['categories']['primaryCategory']['name'],
                'label' => ['displayName' => $row['name'], 'description' => $row['description'], 'languageCode' => 'en']]];
        }

        return $items;
    }

    private function within(AgencySeoTask $task, Business $business, GoogleOperationType $type, \Closure $work): mixed
    {
        $pair = $this->audit->writable($business);
        if ($pair === null || (int) $pair[1]->id !== (int) $task->payload['location_id']) {
            throw new ExecutionRefused('The connected, verified Google location this was prepared for is no longer available.');
        }

        return $this->audit->operate($pair[0], $pair[1], $type, 'Agency SEO profile '.$task->payload['field'],
            fn (string $token) => $work($token, (string) $pair[1]->provider_location_resource_name));
    }

    private function result(AgencySeoTask $task, string $token, string $location, mixed $value, array $rollback): array
    {
        // Google has accepted the write by now. A read-back that fails must not lose it: it is checked again later.
        try {
            $visible = $this->matches($token, $location, $task->payload['field'], $value);
        } catch (\Throwable $e) {
            Log::warning('Agency SEO could not read a profile change back yet.', ['task' => $task->uid, 'exception' => $e::class]);
            $visible = false;
        }

        return $visible
            ? ['status' => TaskStatus::Verified, 'message' => 'Updated on Google and confirmed by reading it back.', 'rollback' => $rollback]
            : ['status' => TaskStatus::Scheduled, 'message' => 'Sent to Google. Google has not shown the new value yet (it may be under review); it is re-checked automatically.', 'rollback' => $rollback];
    }

    private function matches(string $token, string $location, string $field, mixed $value): bool
    {
        if ($field === 'appointment') {
            return in_array($value, array_column($this->client->actionLinks($token, $location), 'uri'), true);
        }
        if ($field === 'attributes') {
            $now = $this->client->attributes($token, $location)['values'] ?? [];

            return array_diff_assoc(array_map('intval', (array) $value), array_map('intval', $now)) === [];
        }
        $profile = $this->client->profile($token, $location);

        return match ($field) {
            'gbp_description' => ($profile['profile']['description'] ?? null) === $value,
            'websiteUri' => rtrim((string) ($profile['websiteUri'] ?? ''), '/') === rtrim((string) $value, '/'),
            'phone' => preg_replace('/\D/', '', (string) ($profile['phoneNumbers']['primaryPhone'] ?? '')) === preg_replace('/\D/', '', (string) $value),
            'hours' => ProfilePlanner::fingerprint($profile['regularHours']['periods'] ?? []) === ProfilePlanner::fingerprint($value),
            'services' => array_diff($value, array_map(fn ($i) => $i['freeFormServiceItem']['label']['displayName'] ?? '', (array) ($profile['serviceItems'] ?? []))) === [],
            'primary_category' => ($profile['categories']['primaryCategory']['displayName'] ?? null) === $value,
            'service_area' => ProfilePlanner::fingerprint($profile['serviceArea']['places']['placeInfos'] ?? []) === ProfilePlanner::fingerprint($value),
            'category' => in_array($value, array_column((array) ($profile['categories']['additionalCategories'] ?? []), 'displayName'), true),
            'special_hours' => ProfilePlanner::fingerprint($profile['specialHours']['specialHourPeriods'] ?? []) === ProfilePlanner::fingerprint($value),
            'service_descriptions' => array_diff(
                array_map(fn (array $v): string => mb_strtolower($v['name']).'|'.$v['description'], $value),
                array_map(fn ($i): string => mb_strtolower((string) ($i['freeFormServiceItem']['label']['displayName'] ?? '')).'|'.($i['freeFormServiceItem']['label']['description'] ?? ''), (array) ($profile['serviceItems'] ?? []))) === [],
            default => false,
        };
    }

    private function read(array $profile, string $field): mixed
    {
        return match ($field) {
            'gbp_description' => $profile['profile']['description'] ?? null,
            'websiteUri' => $profile['websiteUri'] ?? null,
            'phone' => $profile['phoneNumbers'] ?? null,
            'hours' => $profile['regularHours'] ?? null,
            'services', 'service_descriptions' => $profile['serviceItems'] ?? null,
            'special_hours' => $profile['specialHours'] ?? null,
            'category', 'primary_category' => $profile['categories'] ?? null,
            'service_area' => $profile['serviceArea'] ?? null,
            default => throw new ExecutionRefused('This profile field is not supported.'),
        };
    }

    /** @return array{0: string, 1: string} request key and updateMask */
    private function shape(string $field): array
    {
        return match ($field) {
            'gbp_description' => ['profile', 'profile.description'],
            'websiteUri' => ['websiteUri', 'websiteUri'],
            'phone' => ['phoneNumbers', 'phoneNumbers'],
            'hours' => ['regularHours', 'regularHours'],
            'services', 'service_descriptions' => ['serviceItems', 'serviceItems'],
            'special_hours' => ['specialHours', 'specialHours'],
            'category', 'primary_category' => ['categories', 'categories'],
            'service_area' => ['serviceArea', 'serviceArea'],
            default => throw new ExecutionRefused('This profile field is not supported.'),
        };
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function write(string $token, array $profile, string $field, mixed $value): array
    {
        [$key, $mask] = $this->shape($field);
        $body = match ($field) {
            'gbp_description' => ['description' => $value],
            'websiteUri' => $value,
            // Additional numbers already on the profile are kept.
            'phone' => ['primaryPhone' => $value] + (array) ($profile['phoneNumbers'] ?? []),
            'hours' => ['periods' => $value],
            'services' => array_merge((array) ($profile['serviceItems'] ?? []), array_map(fn (string $s): array => [
                'freeFormServiceItem' => ['category' => $profile['categories']['primaryCategory']['name'], 'label' => ['displayName' => $s, 'languageCode' => 'en']],
            ], $value)),
            'special_hours' => ['specialHourPeriods' => $value],
            'service_descriptions' => $this->described($profile, $value),
            // Only the list of places changes; the business type and region stay as they are.
            'service_area' => ['places' => ['placeInfos' => $value]] + (array) ($profile['serviceArea'] ?? []),
            'primary_category' => [
                'primaryCategory' => ['name' => $this->categoryName($token, $profile, (string) $value)],
                'additionalCategories' => array_values(array_map(fn ($c) => ['name' => $c['name']], array_filter(
                    (array) ($profile['categories']['additionalCategories'] ?? []), fn ($c) => ($c['displayName'] ?? null) !== $value))),
            ],
            'category' => [
                'primaryCategory' => ['name' => $profile['categories']['primaryCategory']['name']],
                'additionalCategories' => array_merge(
                    array_map(fn ($c) => ['name' => $c['name']], (array) ($profile['categories']['additionalCategories'] ?? [])),
                    [['name' => $this->categoryName($token, $profile, (string) $value)]]),
            ],
        };

        return [[$key => $body], $mask];
    }

    private function categoryName(string $token, array $profile, string $displayName): string
    {
        return $this->client->category($token, $displayName, (string) ($profile['storefrontAddress']['regionCode'] ?? $profile['serviceArea']['regionCode'] ?? 'US'))
            ?? throw new ExecutionRefused('Google does not offer the category "'.$displayName.'" in this country.');
    }

    private function sendAttributes(AgencySeoTask $task, string $token, string $location, array $values): array
    {
        $wanted = array_map('boolval', $values);
        $now = $this->client->attributes($token, $location)['values'] ?? [];
        $sent = $task->rollback ?? [];
        if (array_key_exists('before', $sent) && $this->matches($token, $location, 'attributes', $wanted)) {
            return ['status' => TaskStatus::Verified, 'message' => 'Updated on Google and confirmed by reading it back.', 'rollback' => $sent];
        }
        $seen = array_intersect_key($now, $wanted);
        ksort($seen);
        if (ProfilePlanner::fingerprint($seen) !== $task->payload['expected']) {
            throw new ExecutionRefused('These attributes were changed on Google after you approved, so nothing was overwritten.');
        }
        // Only attributes that had a value can be put back.
        $task->update(['rollback' => ['before' => $seen]]);
        $this->client->updateAttributes($token, $location, $wanted);

        return $this->result($task, $token, $location, $wanted, ['before' => $seen]);
    }
}
