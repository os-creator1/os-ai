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
| `call.answered` present, `bridged_at` empty | The answer arrived but the bridge failed: see the log lines below (`bridge_result`). |
| `outcome = answered`, `bridged_at` set | The server bridged both legs. If there was still no audio, the problem is media (microphone, network), not signalling. |

## 2. The server's step-by-step log of that call

```bash
cd ~/getmotiongrove.com/current && grep -h "inbound_call\." storage/logs/laravel-*.log | tail -30
```

Steps, in order: `inbound_call.ringing` (legs created) → `inbound_call.claimed` (a phone pressed Answer) → `inbound_call.call_answered_webhook` → `inbound_call.bridge_result` (`caller_answer_ok`, `bridge_ok`) or `inbound_call.claimed_leg_hung_up_before_answer` (with the provider cause) or `inbound_call.answer_timeout`.

## 3. The phone's own trace

Test builds: Settings → Call diagnostics → "Incoming call trace (last call)". It lists, with milliseconds since the wake-up: native push received, native Answer pressed, answer received in JavaScript, WebRTC invitation matched, server claim accepted/refused, SDK answer attempted/resolved/failed, provider leg state changes, server confirmed the bridge, call ended and notification cleanup. The first step that is missing is where the call stopped.

## Deploying this change

No migration. `php artisan config:clear` after deploy. New optional env: `VOICE_ANSWER_CONNECT_SECS` (default 25).
