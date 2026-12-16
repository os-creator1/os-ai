# Diagnosing an incoming call that did not connect

All commands are read-only. They print ids, statuses and provider codes: no phone numbers, keys or credentials.

## 1. What happened to the last incoming call

```bash
cd ~/getmotiongrove.com/current && php artisan tinker --execute='
$c = DB::table("business_voice_calls")->where("kind","inbound")->latest("id")->first(["id","status","outcome","failure_code","hangup_cause","agency_prospecting_channel_id","claimed_leg_id","initiated_at","answered_at","bridged_at","ended_at"]);
echo json_encode($c)."\n";
DB::table("business_voice_call_legs")->where("business_voice_call_id",$c->id)->get(["id","kind","status","created_at","updated_at"])->each(fn($l)=>print(json_encode($l)."\n"));
DB::table("business_voice_call_events")->where("business_voice_call_id",$c->id)->orderBy("id")->get(["event_type","applied","received_at"])->each(fn($e)=>print(json_encode($e)."\n"));
'
```

Read it like this:

| You see | Meaning |
|---|---|
| `failure_code = answer_timeout` | A phone pressed Answer (claimed) but its audio never came up within ~25 s. The call was ended and both legs released. The phone's test-build diagnostics show where it stopped. |
| `failure_code = answer_failed`, `hangup_cause = user_busy`, `answered_at` empty | The claimed audio leg hung up before it ever answered. USER_BUSY is what the phone SDK sends for ANY hang-up before answering (including an app-side timeout or a duplicate socket), not proof that the person declined. |
| No `call.answered` row in the events, but `claimed_leg_id` set | The phone never completed the WebRTC answer. |
| `call.answered` present, `bridged_at` empty | The audio leg answered but Telnyx never confirmed the bridge (`call.bridged`): `failure_code` is `bridge_failed` (a command was refused, or the leg dropped) or `bridge_timeout` (no confirmation within `VOICE_BRIDGE_CONFIRM_SECS`, 15 s). |
| `outcome = answered`, `bridged_at` set | The server bridged both legs. If there was still no audio, the problem is media (microphone, network), not signalling. |

## 2. The server's step-by-step log of that call

```bash
cd ~/getmotiongrove.com/current && grep -h "inbound_call\." storage/logs/laravel-*.log | tail -30
```

Steps, in order: `inbound_call.ringing` (legs created) → `inbound_call.claimed` (a phone pressed Answer) → `inbound_call.call_answered_webhook` → `inbound_call.bridge_result` (`caller_answer_ok`, `bridge_ok`) or `inbound_call.claimed_leg_hung_up_before_answer` (with the provider cause) or `inbound_call.answer_timeout`.

## 3. The phone's own trace

Test builds: Settings → Call diagnostics → "Incoming call trace (last call)". It lists, with milliseconds since the wake-up: native push received, native Answer pressed, answer received in JavaScript, WebRTC invitation matched, server claim accepted/refused, SDK answer attempted/resolved/failed, provider leg state changes, server confirmed the bridge, call ended and notification cleanup. The first step that is missing is where the call stopped.

## Deploying this change

No migration. `php artisan config:clear` after deploy. New optional env: `VOICE_ANSWER_CONNECT_SECS` (default 25) and `VOICE_BRIDGE_CONFIRM_SECS` (default 15).

## Where the phone's SDK answer can stall (Telnyx React Native Voice SDK 1.2.1)

`Call.answer()` runs four awaits in order, and the SDK puts NO timeout on any of them: (1) `getUserMedia` (microphone), (2) `createAnswer`, (3) `waitForIceGatheringComplete` (resolved by a 1 s debounce on candidate/gathering events, so it never resolves if no such event arrives), (4) `connection.sendAndWait(answer)` (a transaction that is resolved only by a reply with the same id and rejected only when the socket closes). The phone's trace shows `provider leg state: connecting` once step 1 starts and `active` only after step 4, so a trace that ends at `connecting` is a stall inside 1-4, and one that never reaches `connecting` is a stall before the SDK was asked to answer.

## Per-call SDK lifecycle traces

Each incoming call has its own trace id (`C…`) and every SDK client its own id (`K…`); steps from different calls or clients are never mixed.
The last 5 call traces (and a short list of line events such as app-state changes, reconnects and client create/close) persist across app
restarts and appear in the line diagnostics.

A trace records: push received, which client the call uses (the shared in-app line is adopted when it is connected, otherwise the call
opens its own), invitation received/matched, answer requested, microphone capture, SDP answer creation, ICE gathering, answer result,
every `peer.close` with the SDK function that called it, every local hang-up, and the provider's own hang-up reason
(`provider ended the call: cause/code/sip`). Phone numbers, ids and tokens are redacted.

How to read it: if a call fails with "Peer connection not created", look just before it for `peer closed (by …)` and
`provider ended the call`. A provider BYE means Telnyx ended the leg (another socket hung up, or the caller left); `peer closed` with no
BYE points at a local close. Two different `K…` ids on one call mean a second socket was opened.

## One calling credential per client (web / android / ios)

Telnyx delivers an invitation to EVERY socket registered on a credential, and a `hangup()` / reject from any of them (a pre-answer hang-up is
USER_BUSY) ends the shared leg for the rest. Until now the browser, the Android phone and the iPhone of one person all signed in with the
same credential, so:

- an outbound "ring my browser first" staff leg was also delivered (and VoIP-pushed) to both phones and to every other open tab;
- any of them dismissing or rejecting it ended the call: `browser_not_answered` with `user_busy` / `normal_clearing` within 1-2 seconds;
- `public/js/crm/mg-softphone.js` rejected every invitation it did not own (immediately, or ~3 s after the server said nothing rang).

Now (`business_voice_browser_credentials.client_key`, `business_voice_call_legs.browser_credential_id`):

- each client signs in with its own credential (`web`; `android` / `ios` from the phone's token);
- an outbound staff leg dials only the placing client's credential;
- an inbound call gets one leg per eligible client credential; a client can only claim or decline the leg dialled to it;
  the server hangs up the losers (`claim()`); no client ever rejects an invitation it does not own;
- the phone's wake-up push, presence and credential renewal are per client.

Deploy: `php artisan migrate` (adds the two columns and swaps two unique indexes). Existing credentials become the `web` credential; each
phone mints its own on next sign-in. No Telnyx account change.
