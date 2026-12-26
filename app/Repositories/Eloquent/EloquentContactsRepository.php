<?php

    namespace App\Repositories\Eloquent;

    use App\Enums\Automation\Workflow\ContactCreationSource;
    use App\Enums\Forms\FormContactResolution;
    use App\Exceptions\GeneralException;
    use App\Jobs\Automation\Workflow\EnrollWorkflowContact;
    use App\Jobs\AutomationJob;
    use App\Library\Contacts\ContactPhone;
    use App\Library\Tool;
    use App\Models\Business;
    use App\Models\Campaigns;
    use App\Models\ContactGroupFields;
    use App\Models\ContactGroups;
    use App\Models\Contacts;
    use App\Models\ContactsCustomField;
    use App\Models\BusinessLocation;
    use App\Models\User;
    use App\Repositories\Contracts\ContactsRepository;
    use App\Rules\Phone;
    use Exception;
    use Illuminate\Database\Eloquent\ModelNotFoundException;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Support\Arr;
    use Illuminate\Support\Facades\Auth;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Validator;
    use Illuminate\Validation\Rule;
    use libphonenumber\NumberParseException;
    use libphonenumber\PhoneNumberUtil;
    use Throwable;

    class EloquentContactsRepository extends EloquentBaseRepository implements ContactsRepository
    {
        /** Called inside the booking transaction, after the Calendar tier-1 and tier-2 locks. */
        public function findOrCreateForBooking(
            BusinessLocation $location,
            ContactGroups $contactGroups,
            string $rawPhone,
            array $input = [],
        ): Contacts {
            [$phone, $phoneForms] = $this->phoneForms($location, $rawPhone);
            $key = ['business_location_id' => $location->id, 'normalized_phone' => $phone];
            if (! DB::table('booking_contact_identity_locks')->where($key)->exists()) {
                DB::table('booking_contact_identity_locks')->insertOrIgnore($key + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->lockBookingIdentity($location, $phone);

            $contact = Contacts::query()->where('business_id', (int) $location->business_id)
                ->where('location_id', $location->id)
                ->whereIn('phone', $phoneForms)->orderBy('id')->first();
            if ($contact !== null) {
                if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'phone' => __('locale.blacklist.phone_was_blacklisted'),
                    ]);
                }
                return $contact;
            }

            $contact = new Contacts(['phone' => $phone]);
            if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => __('locale.blacklist.phone_was_blacklisted'),
                ]);
            }

            $contact->group_id = $contactGroups->id;
            $contact->customer_id = $contactGroups->customer_id;
            $contact->business_id = $contactGroups->business_id;
            $contact->location_id = $location->id;
            $contact->status = Contacts::STATUS_SUBSCRIBE;
            $contact->save();
            $contact->updateFields($input + ['PHONE' => $phone]);

            if ($contact->wasRecentlyCreated && $contact->business_id !== null) {
                dispatch(AutomationJob::forContactCreated((int) $contact->id))->afterCommit();
                dispatch(EnrollWorkflowContact::forContactCreated(
                    (int) $contact->id, ContactCreationSource::Other
                ))->afterCommit();
            }

            $contactGroups->updateCache();

            return $contact;
        }

        /**
         * The canonical phone and every stored form an equivalent number may
         * already carry, for a Contact that belongs to $location's Business
         * (App\Library\Contacts\ContactPhone — the one normalization path).
         *
         * @return array{0: string, 1: list<string>}
         */
        private function phoneForms(BusinessLocation $location, string $rawPhone): array
        {
            $region = ContactPhone::regionFor($location->business, $location);

            return [ContactPhone::canonical($rawPhone, $region), ContactPhone::candidates($rawPhone, $region)];
        }

        /**
         * Whether this number is blacklisted FOR THIS BUSINESS: the Business's
         * own rows, its legacy un-attributed rows (owner = the Business's
         * customer), and platform-admin rows, which apply everywhere.
         *
         * Another Business's opt-out (an inbound STOP is recorded per
         * Business) must never refuse a booking or form at this one, which is
         * what the old number-only lookup did.
         *
         * @param  list<string>  $phoneForms
         */
        private function blacklistedForBusiness(int $businessId, array $phoneForms): bool
        {
            if ($phoneForms === []) {
                return false;
            }

            $customerId = Business::query()->whereKey($businessId)->value('customer_id');

            return \App\Models\Blacklists::query()
                ->whereIn('number', $phoneForms)
                ->where(function ($query) use ($businessId, $customerId): void {
                    $query->where('business_id', $businessId)
                        ->orWhere(function ($legacy) use ($customerId): void {
                            $legacy->whereNull('business_id')->where('user_id', $customerId);
                        })
                        ->orWhereIn('user_id', User::query()->where('is_admin', true)->select('id'));
                })
                ->exists();
        }

        public function lockBookingIdentity(BusinessLocation $location, string $phone): void
        {
            DB::table('booking_contact_identity_locks')
                ->where('business_location_id', $location->id)
                ->where('normalized_phone', $phone)
                ->lockForUpdate()->firstOrFail();
        }

        /**
         * A public Website form's own find-or-create seam. Identity is
         * LOCATION-LOCAL (Blueprint §10): the Contact is looked up by the
         * Business, the already-resolved Location and the phone — the same
         * person at another Location of the same Business is a separate
         * Contact (no cross-Location merge in V1), and another Business's
         * Contact is unreachable because the Business is part of the key.
         *
         * Serialised with the booking seam on the same Location+phone lock
         * (`booking_contact_identity_locks`) so a form submission and a
         * booking racing for one new person cannot create two Contacts.
         *
         * AMBIGUOUS IDENTITY IS NEVER RESOLVED BY GUESSING: when more than
         * one Contact already shares this Location+phone (legacy duplicates)
         * no row is picked or created — the caller records the submission
         * with the Contact link empty so a person can decide.
         *
         * An existing Contact is linked, never modified: an anonymous public
         * submission must not overwrite a Business's own Contact data.
         *
         * @param  array<string, string>  $fields  e.g. ['FIRST_NAME' => ..., 'LAST_NAME' => ...] — written only to a Contact this call creates
         * @return array{0: ?Contacts, 1: string}  the Contact (null when ambiguous) and how it was reached: created | matched | ambiguous
         */
        public function findOrCreateForWebsiteForm(BusinessLocation $location, string $rawPhone, array $fields): array
        {
            [$phone, $phoneForms] = $this->phoneForms($location, $rawPhone);
            $businessId = (int) $location->business_id;

            $key = ['business_location_id' => $location->id, 'normalized_phone' => $phone];
            if (! DB::table('booking_contact_identity_locks')->where($key)->exists()) {
                DB::table('booking_contact_identity_locks')->insertOrIgnore($key + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->lockBookingIdentity($location, $phone);

            $matches = Contacts::query()
                ->where('business_id', $businessId)
                ->where('location_id', $location->id)
                ->whereIn('phone', $phoneForms)
                ->orderBy('id')
                ->limit(2)
                ->get();

            if ($matches->count() > 1) {
                return [null, 'ambiguous'];
            }

            // Blacklisting is re-checked on every call, not only when a new
            // row is about to be created — a phone blacklisted AFTER an
            // earlier, legitimate inquiry must still refuse this one.
            if ($matches->count() === 1) {
                $contact = $matches->first();

                if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'phone' => __('locale.blacklist.phone_was_blacklisted'),
                    ]);
                }

                return [$contact, 'matched'];
            }

            $contact = new Contacts(['phone' => $phone]);
            if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => __('locale.blacklist.phone_was_blacklisted'),
                ]);
            }

            $group = ContactGroups::query()->where('business_id', $businessId)->orderBy('id')->first();
            if ($group === null) {
                $group = $this->store([
                    'name' => 'Contacts', 'business_id' => $businessId, 'user_id' => Business::query()->whereKey($businessId)->value('customer_id'),
                ]);
            }

            $contact->group_id = $group->id;
            $contact->customer_id = $group->customer_id;
            $contact->business_id = $businessId;
            $contact->location_id = $location->id;
            // NOT STATUS_SUBSCRIBE, and no contact-created automation
            // dispatch below: submitting a quote-request form is an
            // inquiry, never messaging consent. The Contact and its CRM
            // link still exist so the business can find and reply to it —
            // only the "this person opted into messaging / triggers
            // automations" side effects are withheld until the business
            // (or the contact, elsewhere) does that explicitly.
            $contact->status = Contacts::STATUS_UNSUBSCRIBE;
            $contact->save();
            $contact->updateFields($fields + ['PHONE' => $phone]);

            return [$contact, 'created'];
        }

        /**
         * Forms V1's find-or-create seam: resolve a standalone form
         * submission to a Contact. Identity is LOCATION-LOCAL (Blueprint §10):
         * Business + the already-resolved Location + phone. The same person at
         * another Location of the same Business is a separate Contact (no
         * cross-Location merge in V1), and another Business's Contact is
         * unreachable because the Business is part of the key.
         *
         * $location MUST be the authoritative row (FormDeploymentResolver
         * re-reads it from persistence); the Business is taken from it, never
         * from the caller.
         *
         * Serialised on the SAME Location+phone lock the booking seam uses
         * (`booking_contact_identity_locks`), so two simultaneous submissions —
         * or a submission racing a booking — for one new person cannot create
         * two Contacts: the second waits, then sees the first's row.
         *
         * AMBIGUOUS IDENTITY IS NEVER RESOLVED BY GUESSING: when more than one
         * Contact already shares this Location+phone (legacy duplicates) no row
         * is picked or created and the caller records the submission with its
         * Contact link empty so a person can decide.
         *
         * An existing Contact is linked, never modified: an anonymous public
         * submission must not overwrite a Business's own Contact data. A new
         * Contact is NOT subscribed and fires no contact-created automation —
         * submitting a form is an inquiry, never messaging consent.
         *
         * @param  array<string, string>  $fields  e.g. ['FIRST_NAME' => ..., 'EMAIL' => ...] — written only to a Contact this call creates
         * @return array{0: ?Contacts, 1: FormContactResolution}
         */
        public function findOrCreateForForm(BusinessLocation $location, string $rawPhone, array $fields): array
        {
            [$phone, $phoneForms] = $this->phoneForms($location, $rawPhone);

            if ($phone === '') {
                return [null, FormContactResolution::None];
            }

            $businessId = (int) $location->business_id;

            // ORDER MATTERS. The lock is taken with a LOCKING (current) read and
            // BEFORE this transaction has run any plain SELECT. A plain SELECT
            // fixes the transaction's REPEATABLE READ snapshot at that moment, so
            // an identity-row `exists()` pre-check issued first would leave the
            // winner of a race invisible to the match query below once the lock
            // is finally granted — and the loser would create a second Contact.
            // Taking the lock first means the first snapshot read happens AFTER
            // any competing submission has committed. The identity row, once it
            // exists, is acquired directly (no S->X upgrade); only the very first
            // submission for a brand-new phone can contend on creating it, and
            // the caller's deadlock retry converges that case.
            $key = ['business_location_id' => $location->id, 'normalized_phone' => $phone];
            $held = DB::table('booking_contact_identity_locks')->where($key)->lockForUpdate()->first();
            if ($held === null) {
                DB::table('booking_contact_identity_locks')->insertOrIgnore($key + [
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->lockBookingIdentity($location, $phone);
            }

            $matches = Contacts::query()
                ->where('business_id', $businessId)
                ->where('location_id', $location->id)
                ->whereIn('phone', $phoneForms)
                ->orderBy('id')
                ->limit(2)
                ->get();

            if ($matches->count() > 1) {
                return [null, FormContactResolution::Ambiguous];
            }

            // Blacklisting is re-checked on every call, not only when a new row
            // is about to be created — a phone blacklisted AFTER an earlier,
            // legitimate inquiry must still refuse this one.
            if ($matches->count() === 1) {
                $contact = $matches->first();

                if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'phone' => __('locale.blacklist.phone_was_blacklisted'),
                    ]);
                }

                return [$contact, FormContactResolution::Matched];
            }

            $contact = new Contacts(['phone' => $phone]);
            if ($this->blacklistedForBusiness((int) $location->business_id, $phoneForms)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => __('locale.blacklist.phone_was_blacklisted'),
                ]);
            }

            $group = ContactGroups::query()->where('business_id', $businessId)->orderBy('id')->first();
            if ($group === null) {
                $group = $this->store([
                    'name' => 'Contacts',
                    'business_id' => $businessId,
                    'user_id' => Business::query()->whereKey($businessId)->value('customer_id'),
                ]);
            }

            $contact->group_id = $group->id;
            $contact->customer_id = $group->customer_id;
            $contact->business_id = $businessId;
            $contact->location_id = $location->id;
            $contact->status = Contacts::STATUS_UNSUBSCRIBE;
            $contact->save();
            $contact->updateFields($fields + ['PHONE' => $phone]);

            return [$contact, FormContactResolution::Created];
        }

        /**
         * EloquentContactsRepository constructor.
         *
         * @param ContactGroups $contactGroups
         */
        public function __construct(ContactGroups $contactGroups)
        {
            parent::__construct($contactGroups);
        }

        /**
         * @param array $input
         *
         * @return ContactGroups
         *
         * @throws GeneralException
         */
        public function store(array $input): ContactGroups
        {
            /** @var ContactGroups $contactGroups */
            $contactGroups = $this->make(Arr::only($input, ['name']));

            if ( ! isset($input['send_welcome_sms'])) {
                $contactGroups->send_welcome_sms = false;
            }

            if ( ! isset($input['unsubscribe_notification'])) {
                $contactGroups->unsubscribe_notification = false;
            }

            if ( ! isset($input['send_keyword_message'])) {
                $contactGroups->send_keyword_message = false;

            }
            if ( ! isset($input['user_id'])) {
                $contactGroups->customer_id = auth()->user()->id;
            } else {
                $contactGroups->customer_id = $input['user_id'];
            }

            // Pass 2 — an explicit selected Business (Business-addressable
            // CRM) always wins over the LegacyBusinessResolver guess.
            $contactGroups->business_id = $input['business_id']
                ?? app(\App\Library\Business\LegacyBusinessResolver::class)->resolveForCustomer((int) $contactGroups->customer_id)?->id;

            $contactGroups->status = true;

            if ( ! $this->save($contactGroups)) {
                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            }

            return $contactGroups;

        }

        /**
         * @param ContactGroups $contactGroups
         *
         * @return bool
         */
        private function save(ContactGroups $contactGroups): bool
        {
            if ( ! $contactGroups->save()) {
                return false;
            }

            return true;
        }

        /**
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return ContactGroups
         * @throws Exception|Throwable
         *
         * @throws Exception
         */
        public function update(ContactGroups $contactGroups, array $input): ContactGroups
        {
            if (isset($input['originator'])) {
                if ($input['originator'] == 'sender_id') {
                    $sender_id = $input['sender_id'];
                } else {
                    $sender_id = $input['phone_number'];
                }
                $input['sender_id'] = $sender_id;
            }

            if ( ! isset($input['send_welcome_sms'])) {
                $input['send_welcome_sms'] = false;
            }

            if ( ! isset($input['unsubscribe_notification'])) {
                $input['unsubscribe_notification'] = false;
            }

            if ( ! isset($input['send_keyword_message'])) {
                $input['send_keyword_message'] = false;
            }

            // Whitelist: customer_id / business_id / batch_id / sending_server / cache are tenancy
            // and provider fields and must never come from the request.
            $input = Arr::only($input, [
                'name', 'sender_id', 'send_welcome_sms', 'unsubscribe_notification',
                'send_keyword_message', 'welcome_sms', 'unsubscribe_sms',
            ]);

            if ( ! $contactGroups->update($input)) {
                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            }

            return $contactGroups;
        }

        /**
         * @param ContactGroups $contactGroups
         *
         * @return bool|null
         * @throws Exception|Throwable
         *
         */
        public function destroy(ContactGroups $contactGroups)
        {
            if ( ! $contactGroups->delete()) {
                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            }

            Contacts::where('customer_id', Auth::user()->id)->where('group_id', $contactGroups->id)->delete();

            return true;

        }

        /**
         * @param array $ids
         *
         * @return mixed
         * @throws Exception|Throwable
         *
         */
        public function batchDestroy(array $ids): bool
        {
            DB::transaction(function () use ($ids) {
                // This won't call eloquent events, change to destroy if needed
                if ($this->query()->whereIn('uid', $ids)->delete()) {
                    return true;
                }

                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            });

            return true;

        }

        /**
         * @param array $ids
         *
         * @return mixed
         * @throws Exception|Throwable
         *
         */
        public function batchActive(array $ids): bool
        {
            DB::transaction(function () use ($ids) {
                if ($this->query()->whereIn('uid', $ids)
                    ->update(['status' => true])
                ) {
                    return true;
                }

                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            });

            return true;
        }

        /**
         * @param array $ids
         *
         * @return mixed
         * @throws Exception|Throwable
         *
         */
        public function batchDisable(array $ids): bool
        {
            DB::transaction(function () use ($ids) {
                if ($this->query()->whereIn('uid', $ids)
                    ->update(['status' => false])
                ) {
                    return true;
                }

                throw new GeneralException(__('locale.exceptions.something_went_wrong'));
            });

            return true;
        }


        /**
         * store new contact
         *
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return JsonResponse
         * @throws Throwable
         */
        public function storeContact(
            ContactGroups $contactGroups,
            array $input,
            ContactCreationSource $creationSource = ContactCreationSource::Other,
        ): JsonResponse
        {

            $phone = str_replace(['+', '(', ')', '-', ' '], '', $input['phone']);
            try {
                $phoneUtil         = PhoneNumberUtil::getInstance();
                $phoneNumberObject = $phoneUtil->parse('+' . $phone);
                $countryCode       = $phoneNumberObject->getCountryCode();
                $isoCode           = $phoneUtil->getRegionCodeForNumber($phoneNumberObject);


                if ($phoneUtil->isPossibleNumber($phoneNumberObject) && ! empty($countryCode) && ! empty($isoCode)) {
                    $contact = Contacts::create([
                        'customer_id' => $contactGroups->customer_id,
                        'business_id' => $contactGroups->business_id,
                        'location_id' => Contacts::singleActiveLocationIdFor($contactGroups->business_id),
                        'group_id'    => $contactGroups->id,
                        'phone'       => $phone,
                        'status'      => 'subscribe',
                        'first_name'  => $input['first_name'],
                        'last_name'   => $input['last_name'],
                    ]);

                    if ($contact) {
                        // B4 Business Automations, contract §6.B — one of the
                        // two in-scope CONTACT_CREATED seams. Dispatched only
                        // AFTER the outermost transaction commits (or
                        // immediately when there is none), only for a Contact
                        // with an explicit business_id, and always queued —
                        // no action/provider work runs inside this request.
                        if ($contact->business_id !== null) {
                            dispatch(AutomationJob::forContactCreated((int) $contact->id))->afterCommit();

                            // Automations V2-C — the v2 trigger runs BESIDE B4's
                            // dispatch above, never instead of it (§15.1): both
                            // engines are live until V2-G retires B4, and a
                            // customer's existing B4 automations must keep
                            // behaving exactly as they did. Same conditions as
                            // B4's — Business-scoped only, after commit, always
                            // queued — and the creation source is the one the
                            // caller declared, never inferred here.
                            dispatch(EnrollWorkflowContact::forContactCreated((int) $contact->id, $creationSource))->afterCommit();
                        }


                        $sendMessage = new EloquentCampaignRepository($campaign = new Campaigns());

                        if ($contactGroups->send_welcome_sms && $contactGroups->welcome_sms) {
                            $message = Tool::renderSMS($contactGroups->welcome_sms, [
                                'first_name' => $input['FIRST_NAME'],
                                'last_name'  => $input['LAST_NAME'],
                            ]);

                            $sendMessage->quickSend($campaign, [
                                'sender_id'    => $contactGroups->sender_id,
                                'sms_type'     => 'plain',
                                'message'      => $message,
                                'recipient'    => $phoneNumberObject->getNationalNumber(),
                                'user'         => User::find($contactGroups->customer_id),
                                'country_code' => $countryCode,
                                'region_code'  => $isoCode,
                                'exist_c_code' => 'yes',
                            ]);

                        }

                        if ($contactGroups->signup_sms) {

                            $message = Tool::renderSMS($contactGroups->signup_sms, [
                                'first_name' => $input['FIRST_NAME'],
                                'last_name'  => $input['LAST_NAME'],
                            ]);

                            $sendMessage->quickSend($campaign, [
                                'sender_id'    => $contactGroups->sender_id,
                                'sms_type'     => 'plain',
                                'message'      => $message,
                                'recipient'    => $phoneNumberObject->getNationalNumber(),
                                'user'         => User::find($contactGroups->customer_id),
                                'country_code' => $countryCode,
                                'region_code'  => $isoCode,
                                'exist_c_code' => 'yes',
                            ]);

                        }

                        $contactGroups->updateCache();

                        return response()->json([
                            'status'  => 'success',
                            'contact' => $contact,
                            'message' => __('locale.contacts.contact_successfully_added'),
                        ]);
                    }

                    return response()->json([
                        'status'  => 'error',
                        'message' => __('locale.exceptions.something_went_wrong'),
                    ]);
                }

                return response()->json([
                    'status'  => 'error',
                    'message' => __('locale.customer.invalid_phone_number', ['phone' => $phone]),
                ]);
            } catch (NumberParseException $exception) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $exception->getMessage(),
                ]);
            }

        }

        /**
         * update contact status
         *
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return bool
         */
        public function updateContactStatus(ContactGroups $contactGroups, array $input): bool
        {
            try {
                $contact = Contacts::where('group_id', $contactGroups->id)->where('uid', $input['id'])->first();

                if ($contact) {
                    if ($contact->status == 'subscribe') {
                        $status = 'unsubscribe';
                    } else {
                        $status = 'subscribe';
                    }

                    if ($contact->update(['status' => $status])) {

                        $contactGroups->updateCache();

                        return true;
                    }

                    return false;
                }

                return false;

            } catch (ModelNotFoundException) {
                return false;
            }
        }

        /**
         * update single contact information
         *
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return bool
         */
        public function updateContact(ContactGroups $contactGroups, array $input): bool
        {

            $contact = Contacts::where('group_id', $contactGroups->id)->where('uid', $input['contact_id'])->first();

            if ($contact) {

                $phone = str_replace(['+', '(', ')', '-', ' '], '', $input['phone']);
                try {
                    $phoneUtil         = PhoneNumberUtil::getInstance();
                    $phoneNumberObject = $phoneUtil->parse('+' . $phone);
                    $countryCode       = $phoneNumberObject->getCountryCode();
                    $isoCode           = $phoneUtil->getRegionCodeForNumber($phoneNumberObject);


                    if ($phoneUtil->isPossibleNumber($phoneNumberObject) && ! empty($countryCode) && ! empty($isoCode)) {
                        if (isset($input['custom']) && is_array($input['custom']) && count($input['custom']) > 0) {
                            ContactsCustomField::where('contact_id', $contact->id)->delete();
                            foreach ($input['custom'] as $value) {
                                $value['contact_id'] = $contact->id;
                                ContactsCustomField::create($value);
                            }
                        }
                        $data          = array_except($input, ['custom', 'contact_id']);
                        $data['phone'] = $phone;

                        if ($contact->update($data)) {
                            return true;
                        }
                    }
                } catch (NumberParseException) {
                    return false;
                }

                return false;
            }

            return false;

        }

        /**
         * delete single contact from group
         *
         * @param ContactGroups $contactGroups
         * @param string        $id
         *
         * @return bool
         */
        public function contactDestroy(ContactGroups $contactGroups, string $id): bool
        {
            $contact = Contacts::where('group_id', $contactGroups->id)->where('uid', $id)->first();
            if ($contact) {

                $contact->delete();

                $contactGroups->updateCache();

                return true;
            }

            return false;
        }

        /**
         * bulk contacts subscribe
         *
         * @param ContactGroups $contactGroups
         * @param array         $ids
         *
         * @return bool
         */
        public function batchContactSubscribe(ContactGroups $contactGroups, array $ids): bool
        {
            $status = Contacts::where('group_id', $contactGroups->id)->whereIn('uid', $ids)->update([
                'status' => 'subscribe',
            ]);

            if ($status) {

                $contactGroups->updateCache();

                return true;
            }

            return false;
        }

        /**
         * bulk contact unsubscribe
         *
         * @param ContactGroups $contactGroups
         * @param array         $ids
         *
         * @return bool
         */
        public function batchContactUnsubscribe(ContactGroups $contactGroups, array $ids): bool
        {
            $status = Contacts::where('group_id', $contactGroups->id)->whereIn('uid', $ids)->update([
                'status' => 'unsubscribe',
            ]);

            if ($status) {

                $contactGroups->updateCache();

                return true;
            }

            return false;
        }

        /**
         * bulk copy from one group to another group
         *
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return bool
         */
        public function batchContactCopy(ContactGroups $contactGroups, array $input): bool
        {
            $phone_numbers = Contacts::where('group_id', $input['target_group'])->pluck('phone')->toArray();
            $existing_list = Contacts::where('group_id', $contactGroups->id)->whereIn('uid', $input['ids'])->cursor();

            foreach ($existing_list as $list) {
                if ( ! in_array($list->phone, $phone_numbers)) {
                    $new_list           = $list->replicate();
                    $new_list->group_id = $input['target_group'];
                    $new_list->save();
                }
            }

            $target_group = ContactGroups::find($input['target_group']);
            $target_group?->updateCache();

            return true;
        }

        /**
         * bulk move from one group to another group
         *
         * @param ContactGroups $contactGroups
         * @param array         $input
         *
         * @return bool
         */
        public function batchContactMove(ContactGroups $contactGroups, array $input): bool
        {
            $existing_list = Contacts::where('group_id', $contactGroups->id)->whereIn('uid', $input['ids'])->update([
                'group_id' => $input['target_group'],
            ]);

            if ($existing_list) {
                $target_group = ContactGroups::find($input['target_group']);
                $target_group?->updateCache();
                $contactGroups->updateCache();

                return true;
            }

            return false;
        }

        /**
         * bulk contacts delete from group
         *
         * @param ContactGroups $contactGroups
         * @param array         $ids
         *
         * @return bool
         */
        public function batchContactDestroy(ContactGroups $contactGroups, array $ids): bool
        {
            $status = Contacts::where('group_id', $contactGroups->id)->whereIn('uid', $ids)->delete();
            if ($status) {
                $contactGroups->updateCache();

                return true;
            }

            return false;
        }

        /*Version 3.9*/

        public function updateOrCreateFieldsFromRequest(ContactGroups $contactGroups, array $input)
        {

            $rules    = [];
            $messages = [];

            // Check if filed does not have EMAIL tag
            $conflict_tag = false;
            $tags         = [];
            foreach ($input['fields'] as $key => $item) {
                // If email field
                if ($contactGroups->getPhoneField()->uid != $item['uid']) {
                    // check required input
                    $rules['fields.' . $key . '.label'] = 'required';
                    $rules['fields.' . $key . '.tag']   = 'required|alpha_dash';

                    $messages['fields.' . $key . '.label_required'] = __('locale.fields.label_required', ['number' => $key]);
                    $messages['fields.' . $key . '.tag_required']   = __('locale.fields.tag_required', ['number' => $key]);
                    $messages['fields.' . $key . '.tag_alpha_dash'] = __('locale.fields.tag_alpha_dash', ['number' => $key]);

                    // Check tag existence
                    $tag = ContactGroupFields::formatTag($item['tag']);
                    if (in_array($tag, $tags)) {
                        $conflict_tag = true;
                    }
                    $tags[] = $tag;
                }
            }
            if ($conflict_tag) {
                $rules['conflict_field_tags'] = 'required';
            }

            $validator = Validator::make($input, $rules, $messages);

            if ($validator->fails()) {
                return $validator;
            }

            // Save fields
            $saved_ids = [];
            foreach ($input['fields'] as $item) {

                // A field is looked up INSIDE this list. A uid that names another
                // list's field — another Business's included — or none at all is
                // treated as a new field of THIS list: knowing a foreign field's uid
                // never lets a save rewrite, re-home or (below) delete it.
                $field = ContactGroupFields::query()
                    ->where('contact_group_id', $contactGroups->id)
                    ->where('uid', $item['uid'])
                    ->first();
                if ( ! $field) {
                    $field                   = new ContactGroupFields();
                    $field->contact_group_id = $contactGroups->id;
                }

                // If email field
                if ($contactGroups->getPhoneField()->uid != $field->uid) {
                    // save existing field
                    $item['tag'] = ContactGroupFields::formatTag($item['tag']);
                    if (isset($item['required']) && $item['required']) {
                        $item['required'] = 1;
                    } else {
                        $item['required'] = 0;
                    }

                    if (isset($item['visible']) && $item['visible']) {
                        $item['visible'] = 1;
                    } else {
                        $item['visible'] = 0;
                    }

                    $field->fill($item);

                    // `contact_group_id` is mass-assignable: a posted value must never
                    // move a field into (or out of) a list other than this one.
                    $field->contact_group_id = $contactGroups->id;

                } else {
                    $field->label         = $item['label'];
                    $field->default_value = $item['default_value'];
                }


                // dump($field);

                $field->save();

                // store save ids
                $saved_ids[] = $field->uid;
            }
            // Delete fields
            foreach ($contactGroups->getFields as $field) {
                if ( ! in_array($field->uid, $saved_ids) && $field->uid != $contactGroups->getPhoneField()->uid) {
                    $field->delete();
                }
            }

            return $validator;

        }

        /**
         * @throws Throwable
         */
        public function createContactFromRequest(
            ContactGroups $contactGroups,
            array $input,
            ContactCreationSource $creationSource = ContactCreationSource::Other,
            ?int $locationId = null,
        )
        {
            $messages = [];
            foreach ($contactGroups->getFields as $field) {
                if ($field->tag == 'PHONE') {
                    $messages[$field->tag . '.required'] = __('locale.contacts.validation_required', ['field' => $field->label]);
                    $messages[$field->tag . '.number']   = __('locale.contacts.validation_not_phone', ['field' => $field->label]);
                } else if ($field->required) {
                    $messages[$field->tag . '.required'] = __('locale.contacts.validation_required', ['field' => $field->label]);
                }
            }


            $rules = $contactGroups->getFieldRules();
            // The one canonical form (ContactPhone): an explicit international
            // number keeps its digits exactly as before, and a number typed
            // without a country code resolves against the Business's own
            // country when — and only when — that yields a valid number there.
            $region = ContactPhone::regionFor(
                $contactGroups->business_id === null ? null : Business::query()->find($contactGroups->business_id)
            );
            $phone = isset($input['PHONE']) ? ContactPhone::canonical($input['PHONE'], $region) : '';

            if (isset($input['PHONE'])) {
                // updateFields() writes the PHONE field back onto contacts.phone;
                // it must receive the canonical value, never the raw typing.
                $input['PHONE'] = $phone;
            }

            $rules['PHONE'] = [
                'required',
                new Phone($phone),
                // Identity is Business + Location + normalized phone (Blueprint §10)
                // when the caller names the Location the Contact is being created at:
                // the same number in another list of that Location is the same
                // Contact, and the same number at another Location is a separate one.
                // A caller that names none keeps the per-list rule.
                Rule::unique('contacts')->where(function ($query) use ($contactGroups, $locationId) {
                    return $locationId === null
                        ? $query->where('group_id', $contactGroups->id)
                        : $query->where('business_id', $contactGroups->business_id)->where('location_id', $locationId);
                }),
            ];

            // The number is validated in the form it is stored and matched in
            // (digits only), so "+1 (415) 555-0151" is the SAME contact as
            // "14155550151": the per-list unique rule must see the normalized value,
            // or a re-typed number would slip past it, match the existing row below,
            // and silently overwrite that contact's details and re-subscribe it.
            $validator = Validator::make(array_merge($input, ['PHONE' => $phone]), $rules, $messages);


            $subscriber = $contactGroups->subscribers()->firstOrNew(
                $locationId === null ? ['phone' => trim($phone)] : ['phone' => trim($phone), 'location_id' => $locationId]
            );

            if ($subscriber->isListedInBlacklist()) {
                $validator->after(function ($validator) {
                    $validator->errors()->add('phone', __('locale.blacklist.phone_was_blacklisted'));
                });
            }

            // A row written before canonicalization (the same number in its
            // national form) is the same Contact: refuse it exactly as the
            // unique rule refuses the canonical form, instead of letting the
            // re-typed number create a duplicate beside it.
            $historicalForms = array_values(array_diff(ContactPhone::candidates($input['PHONE'] ?? '', $region), [$phone]));

            if ($historicalForms !== []) {
                $validator->after(function ($validator) use ($historicalForms, $contactGroups, $locationId) {
                    $exists = Contacts::query()
                        ->whereIn('phone', $historicalForms)
                        ->where(function ($query) use ($contactGroups, $locationId) {
                            $locationId === null
                                ? $query->where('group_id', $contactGroups->id)
                                : $query->where('business_id', $contactGroups->business_id)->where('location_id', $locationId);
                        })
                        ->exists();

                    if ($exists) {
                        $validator->errors()->add('PHONE', __('validation.unique', ['attribute' => 'PHONE']));
                    }
                });
            }

            if ($validator->fails()) {
                return [$validator, null];
            }

            $isNewSubscriber = ! $subscriber->exists;

            $subscriber->group_id    = $contactGroups->id;
            $subscriber->customer_id = $contactGroups->customer_id;
            $subscriber->business_id = $contactGroups->business_id;
            $subscriber->status      = 'subscribe';

            if ($isNewSubscriber) {
                // firstOrNew() matched no existing row: a genuinely new
                // Contact, so its Location is resolved now, once, from the
                // group's own Business. An existing (re-saved) subscriber
                // keeps whatever location_id it already has.
                $subscriber->location_id = $locationId ?? Contacts::singleActiveLocationIdFor($contactGroups->business_id);
            }

            $subscriber->save();

            $subscriber->updateFields($input);

            // B4 Business Automations, contract §6.B — the second in-scope
            // CONTACT_CREATED seam. firstOrNew() above may have matched an
            // EXISTING subscriber, so only a genuinely newly-created,
            // Business-scoped Contact triggers; dispatch is deferred until
            // after commit and always queued.
            if ($subscriber->wasRecentlyCreated && $subscriber->business_id !== null) {
                dispatch(AutomationJob::forContactCreated((int) $subscriber->id))->afterCommit();

                // Automations V2-C — beside B4's dispatch, under the SAME
                // conditions: firstOrNew() above may have matched an existing
                // subscriber, and re-saving one is not a creation, so only a
                // genuinely new, Business-scoped Contact triggers a v2
                // enrollment. The source is the caller's declaration — this is
                // the seam the public opt-in form and the in-app "Add contact"
                // form share, and only the caller knows which one it is.
                dispatch(EnrollWorkflowContact::forContactCreated((int) $subscriber->id, $creationSource))->afterCommit();
            }

            $contactGroups->updateCache();

            $sendGroupTexts = function () use ($contactGroups, $input, $phone): void {
                $sendMessage = new EloquentCampaignRepository($campaign = new Campaigns());

                $phoneUtil         = PhoneNumberUtil::getInstance();
                $phoneNumberObject = $phoneUtil->parse('+' . $phone);
                $countryCode       = $phoneNumberObject->getCountryCode();
                $isoCode           = $phoneUtil->getRegionCodeForNumber($phoneNumberObject);

                if ($contactGroups->send_welcome_sms && $contactGroups->welcome_sms) {
                    $message = Tool::renderSMS($contactGroups->welcome_sms, [
                        'FIRST_NAME' => $input['FIRST_NAME'],
                        'LAST_NAME'  => $input['LAST_NAME'],
                    ]);

                    $sendMessage->quickSend($campaign, [
                        'sender_id'    => $contactGroups->sender_id,
                        'sms_type'     => 'plain',
                        'message'      => $message,
                        'recipient'    => $phoneNumberObject->getNationalNumber(),
                        'user'         => User::find($contactGroups->customer_id),
                        'country_code' => $countryCode,
                        'region_code'  => $isoCode,
                        'exist_c_code' => 'yes',
                    ]);

                }

                if ($contactGroups->signup_sms) {

                    $message = Tool::renderSMS($contactGroups->signup_sms, [
                        'FIRST_NAME' => $input['FIRST_NAME'],
                        'LAST_NAME'  => $input['LAST_NAME'],
                    ]);

                    $sendMessage->quickSend($campaign, [
                        'sender_id'    => $contactGroups->sender_id,
                        'sms_type'     => 'plain',
                        'message'      => $message,
                        'recipient'    => $phoneNumberObject->getNationalNumber(),
                        'user'         => User::find($contactGroups->customer_id),
                        'country_code' => $countryCode,
                        'region_code'  => $isoCode,
                        'exist_c_code' => 'yes',
                    ]);

                }
            };

            // A text cannot be recalled. A caller that creates contacts inside its own transaction (which may still roll
            // back, or be retried) gets the texts only once that transaction has committed; everyone else, at once.
            if (DB::transactionLevel() === 0) {
                $sendGroupTexts();
            } else {
                DB::afterCommit(function () use ($sendGroupTexts): void {
                    rescue($sendGroupTexts);
                });
            }

            $contactGroups->updateCache();

            return [$validator, $subscriber];

        }

    }
