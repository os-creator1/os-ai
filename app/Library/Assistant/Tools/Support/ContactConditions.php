<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Models\BusinessLocation;
use App\Models\ContactTag;
use App\Models\CustomFieldDefinition;
use App\Models\Tag;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The fixed set of conditions a contact can be matched on. The model only fills in these keys; every one is turned into
 * a query here, so there is no free-form filtering and nothing outside the Business can be reached. The caller applies
 * the Business and actor scope to the query before this adds anything.
 */
final class ContactConditions
{
    public const PERIODS = ['today', 'this_week', 'last_week', 'this_month', 'last_month', 'last_7_days', 'last_30_days', 'last_90_days', 'this_year'];

    /** @return array<string, mixed> */
    public static function rules(string $prefix = 'where'): array
    {
        $period = 'nullable|string|in:' . implode(',', self::PERIODS);

        return [
            $prefix => ['nullable', 'array:status,added,inquired,has_email,has_opportunity,has_appointment,without_tag,location,field,value'],
            "{$prefix}.status" => ['nullable', 'string', 'in:subscribed,unsubscribed'],
            "{$prefix}.added" => explode('|', $period),
            "{$prefix}.inquired" => explode('|', $period),
            "{$prefix}.has_email" => ['nullable', 'boolean'],
            "{$prefix}.has_opportunity" => ['nullable', 'boolean'],
            "{$prefix}.has_appointment" => ['nullable', 'boolean'],
            "{$prefix}.without_tag" => ['nullable', 'string', 'max:60'],
            "{$prefix}.location" => ['nullable', 'string', 'max:120'],
            "{$prefix}.field" => ['nullable', 'string', 'max:80'],
            "{$prefix}.value" => ['nullable', 'string', 'max:191'],
        ];
    }

    /** @param array<string, mixed> $where */
    public function apply(Builder $query, AssistantContext $context, array $where): void
    {
        $where = array_filter($where, fn ($v): bool => $v !== null && $v !== '');

        // A condition that narrows nothing would silently mean "everyone".
        if ($where === [] || (isset($where['value']) && ! isset($where['field']))) {
            throw new AssistantMissingInformation([isset($where['value']) ? "Which field should be \"{$where['value']}\"? Or did you mean a tag or group?" : 'Which contacts? The condition is empty.']);
        }

        if (isset($where['status'])) {
            $query->where('contacts.status', $where['status'] === 'subscribed' ? 'subscribe' : 'unsubscribe');
        }

        if (isset($where['added'])) {
            $query->whereBetween('contacts.created_at', $this->period($context, (string) $where['added']));
        }

        // "Inquired": they sent a form or wrote to the business in that time.
        if (isset($where['inquired'])) {
            [$from, $to] = $this->period($context, (string) $where['inquired']);
            $business = $context->business->id;
            $query->where(function (Builder $q) use ($from, $to, $business): void {
                foreach (['form_submissions', 'website_form_submissions'] as $table) {
                    $q->orWhereIn('contacts.id', DB::table($table)->whereNotNull('contact_id')->whereBetween('created_at', [$from, $to])->select('contact_id'));
                }

                $q->orWhereIn('contacts.id', DB::table('chat_boxes')->join('chat_box_messages', 'chat_box_messages.box_id', '=', 'chat_boxes.id')
                    ->where('chat_boxes.business_id', $business)->whereNotNull('chat_boxes.contact_id')->where('chat_box_messages.direction', 'incoming')
                    ->whereBetween('chat_box_messages.created_at', [$from, $to])->select('chat_boxes.contact_id'));
            });
        }

        if (isset($where['has_email'])) {
            $email = DB::table('contacts_custom_field')->join('contact_group_fields', 'contact_group_fields.id', '=', 'contacts_custom_field.field_id')
                ->whereRaw('LOWER(contact_group_fields.tag) = ?', ['email'])->where('contacts_custom_field.value', '!=', '')->select('contacts_custom_field.contact_id');
            $where['has_email'] ? $query->whereIn('contacts.id', $email) : $query->whereNotIn('contacts.id', $email);
        }

        foreach (['has_opportunity' => 'crm_opportunities', 'has_appointment' => 'appointments'] as $key => $table) {
            if (isset($where[$key])) {
                $ids = DB::table($table)->where('business_id', $context->business->id)->whereNotNull('contact_id')->select('contact_id');
                $where[$key] ? $query->whereIn('contacts.id', $ids) : $query->whereNotIn('contacts.id', $ids);
            }
        }

        if (isset($where['without_tag'])) {
            $tag = Tag::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $where['without_tag']))])->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a tag called \"{$where['without_tag']}\". Which tag?"]);
            $query->whereNotIn('contacts.id', ContactTag::query()->where('tag_id', $tag->id)->select('contact_id'));
        }

        if (isset($where['location'])) {
            $location = BusinessLocation::query()->where('business_id', $context->business->id)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $where['location']))])->first()
                ?? throw new AssistantMissingInformation(["I couldn't find a location called \"{$where['location']}\". Which location?"]);
            $query->where('contacts.location_id', $location->id);
        }

        if (isset($where['field'])) {
            if (! isset($where['value'])) {
                throw new AssistantMissingInformation(["What should {$where['field']} be?"]);
            }

            $definition = CustomFieldDefinition::query()->where('business_id', $context->business->id)->where('entity', CustomFieldDefinition::ENTITY_CONTACT)
                ->whereRaw('LOWER(label) = ?', [mb_strtolower(trim((string) $where['field']))])->first();
            $legacy = DB::table('contacts_custom_field')->join('contact_group_fields', 'contact_group_fields.id', '=', 'contacts_custom_field.field_id')
                ->whereRaw('LOWER(contact_group_fields.label) = ?', [mb_strtolower(trim((string) $where['field']))])
                ->where('contacts_custom_field.value', (string) $where['value'])->select('contacts_custom_field.contact_id');

            if ($definition === null) {
                $query->whereIn('contacts.id', $legacy);

                return;
            }

            $column = match ($definition->type instanceof \BackedEnum ? $definition->type->value : (string) $definition->type) {
                'number' => 'value_number',
                'date' => 'value_date',
                default => 'value_text',
            };
            $query->whereIn('contacts.id', DB::table('custom_field_values')->where('definition_id', $definition->id)->where($column, (string) $where['value'])->select('contact_id'));
        }
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} in the application's timezone, on the Business's calendar */
    public function period(AssistantContext $context, string $period): array
    {
        $now = CarbonImmutable::now($context->business->timezone ?: config('app.timezone'));
        [$from, $to] = match ($period) {
            'today' => [$now->startOfDay(), $now->endOfDay()],
            'this_week' => [$now->startOfWeek(), $now->endOfDay()],
            'last_week' => [$now->subWeek()->startOfWeek(), $now->subWeek()->endOfWeek()],
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'last_7_days' => [$now->subDays(7), $now],
            'last_30_days' => [$now->subDays(30), $now],
            'last_90_days' => [$now->subDays(90), $now],
            default => [$now->startOfYear(), $now->endOfDay()],
        };

        return [$from->setTimezone(config('app.timezone')), $to->setTimezone(config('app.timezone'))];
    }
}
