# Notification Delivery Design: Notification Lists, Alarm Manager, Chat Channels and Escalation

Status: **Proposal**, for discussion. No behaviour changes with this document.

Related: [#718](https://github.com/Cacti/plugin_thold/issues/718) (Telegram with graph image),
[#240](https://github.com/Cacti/plugin_thold/issues/240) (webhooks, "notification plugin system"),
[#118](https://github.com/Cacti/plugin_thold/issues/118) (different bodies per list, more than one list per threshold),
[#31](https://github.com/Cacti/plugin_thold/issues/31) (site and criticality routing),
[#873](https://github.com/Cacti/plugin_thold/issues/873) (maintenance windows),
[Cacti/cacti#2840](https://github.com/Cacti/cacti/issues/2840) (more transports, Notification Lists into core),
[Cacti/cacti#7781](https://github.com/Cacti/cacti/issues/7781) (transports as plugins over an event stream, escalation),
[Cacti/plugin_alarmmanager](https://github.com/Cacti/plugin_alarmmanager),
[Cacti/plugin_credentials](https://github.com/Cacti/plugin_credentials).

---

## 1. Summary

Thold's Notification Lists were designed for email. Users now want the same alert to reach email **and**
Slack, Microsoft Teams, Telegram, SMS, PagerDuty or a webhook, with the graph image, and to escalate when
nobody responds.

Most of the delivery machinery already exists in **Alarm Manager**:
- destinations with encrypted credentials (email, webhook, REST, script, SNMP trap, syslog, plus Slack,
  Teams Workflows, Telegram, Twilio, PagerDuty and ServiceNow presets);
- per-destination queues with retries, rate limits, `Retry-After` and idempotency keys;
- rules, maintenance schedules, notification hours, acknowledgment, cooldown and per-destination templates;
- a producer bridge that lets a source plugin hand an event to Alarm Manager and fall back to its own
  delivery when Alarm Manager is absent.

What Alarm Manager does not yet have, and what this proposal is about:

| Gap | Today |
|---|---|
| **Who** to notify (Notification Lists) | Recipients are fixed inside each destination. Thold's list assignments are never sent. |
| **Graph images** | The event has no graph reference. Telegram uses `sendMessage` and Slack `chat.postMessage` (text only). Email attachments are static destination configuration. |
| **Escalation** | No timed steps. `reminder` events exist only when thold's `repeat_alert` fires. |
| **Email parity** | No BCC, format files, inline `<GRAPH>` or "send separately". |
| **Thold integration** | Thold does not call Alarm Manager anywhere. |

**Recommendation:** split responsibilities rather than building a second delivery engine inside thold.

| Concern | Owner |
|---|---|
| **Who**: Notification Lists, their To/BCC, and their assignment to thresholds, templates and devices | **Thold** |
| **What happened**: alert, warning, restoral, re-alert, rendered subject and body, graph reference | **Thold** (producer) |
| **How**: destinations, credentials, queues, retries, rules, maintenance, acknowledgment state, **escalation** | **Alarm Manager** |
| **Secrets**, when the Credentials plugin is installed: tokens, passwords and webhook URLs, optionally held in an external vault | **Credentials plugin** (section 7); otherwise Alarm Manager's own store |
| **Fallback** when Alarm Manager is not installed or cannot run | Thold's existing `thold_mail()`, commands and `notification_queue`, unchanged |

Email-only installs that never enable Alarm Manager see no change.

**Long-term direction (section 12):** Credentials, Alarm Manager (as core *Alerts*) and Notification Lists
should all move into Cacti core on `develop` (1.3). They should stay two separate subsystems: Credentials
becomes the single secret store for all of Cacti, including SNMP. Alerts consumes it, and is built on
the core notification API that is already in `develop`. Sections 3-7 describe the plugin-based design for
Cacti 1.2.x, and they become the compatibility path into the core design. Section 12.8 lists the Cacti core
pull requests, merged and open, that this work builds on.

---

## 2. User-facing model

This matches the three-layer model used by Grafana (integration, contact point, notification policy),
Alertmanager (`*_configs`, receiver, route), Zabbix (media type, user/group, action steps), PRTG
(notification method, template, trigger escalation) and PagerDuty (integration, team, escalation policy).

| Layer | Name in the UI | Where it lives |
|---|---|---|
| Delivery method plus credentials | **Destination** (Alarm Manager's existing term) | Alarm Manager > Alarm Destinations |
| Who gets told | **Notification List** | Thold > Notification Lists (existing page) |
| Target inside a method | **Target** (email address, Telegram chat ID, Slack channel ID, phone number) | On the list's Destinations tab |
| What happens when nobody responds | **Escalation policy** | On the list's Escalation tab, stored by Alarm Manager |

### 2.1 Email is a destination, but it does not look different

Internally email is just another destination type. To avoid confusing email-only users:

1. Alarm Manager seeds one built-in **"Cacti Mailer"** email destination that uses Cacti's SMTP settings,
   needs no configuration and cannot be deleted.
2. The list's **General** tab keeps To, BCC and the format file exactly as now. Those fields are that list's
   targets for the Cacti Mailer destination.
3. Recipients belong to the **list**, not to the destination. One email destination serves every list;
   sites do not need one email destination per team.
4. "Channel" is avoided as a name because in Slack and Teams a channel is the *target*.

### 2.2 Notification List pages after the change

| Tab | Shown when | Content |
|---|---|---|
| General | always | Name, enabled, description, To, BCC, format file (unchanged) |
| Devices / Thresholds / Templates | always | Unchanged |
| **Destinations** | Alarm Manager enabled | Attached destinations. Per row: target override, events (Alert, Warning, Restoral, Device Down, Device Up), optional subject/body template, enabled |
| **Escalation** | Alarm Manager enabled | Ordered steps, stop on acknowledge, restoral audience, respect maintenance |

Example escalation:

| Step | After | Condition | Notify | Repeat |
|---|---|---|---|---|
| 1 | 0 min | alarm raised | this list (email and its destinations) | none |
| 2 | 15 min | still active and not acknowledged | list "On-call" | every 15 min, at most 4 times |
| 3 | 60 min | still active and not acknowledged | list "Management" and destination "PagerDuty" | none |

Both new tabs are added through thold's existing `notify_list_tabs` and `notify_list_display` hooks, so the
tab code lives in Alarm Manager.

---

## 3. How the pieces talk

```
 Thold (producer)                                   Alarm Manager
 ───────────────────────────────────────────        ──────────────────────────────────────────────
 evaluate.php  thold_mail_notification()  ─┐
                                            ├─► thold_notify_dispatch($event)
                                            │     │
                                            │     ├─ AlarmManagerProducerBridge::publish('thold', …)
                                            │     │        └─ api_plugin_hook_function('alarmmanager_submit', $envelope) ─► ingest, rules,
                                            │     │                                                                         list routing,
                                            │     │   decision = ['owned' => bool, 'channels' => ['email','script']]        escalation,
                                            │     │                                                                         delivery workers
                                            │     └─ if !owns($decision,'email')  thold_mail()   (legacy, unchanged)
                                            │        if !owns($decision,'script') trigger_cmd_* (legacy, unchanged)
 polling.php   device down / recovering ────┘
               alarmmanager_device_bridge_decision($host, 'raised'|'recovered')  ◄── Alarm Manager owns device events
               if !owns(…,'email') thold_mail(…, 'thold_dhost_mail'|'thold_uhost_mail')

 Hook: alarmmanager_event_context  ◄────────────────────────────────── called by Alarm Manager for every event
       (thold adds notification lists, recipients, graphs)

 Hook: alarmmanager_acknowledge    ───────────────────────────────────► sets stream acknowledged, stops escalation
 Hook: thold_alarm_acknowledged    ◄─────────────────────────────────── ack done in Alarm Manager UI
```

### 3.1 Hooks and functions: existing versus proposed

| Name | Kind | Implemented by | Called by | Status |
|---|---|---|---|---|
| `alarmmanager_submit` | Cacti plugin hook | Alarm Manager | producers (via bridge) | **exists** |
| `AlarmManagerProducerBridge::publish()` / `::owns()` | class copied into producer | Alarm Manager ships it, thold vendors it | thold | **exists**, not wired into thold |
| `alarmmanager_device_bridge_decision()` / `alarmmanager_device_bridge_owns()` | functions in `integrations/device_bridge.php` | Alarm Manager | thold device paths | **exists**, not wired into thold |
| `notify_list_tabs`, `notify_list_display` | Cacti plugin hooks | thold fires them | Alarm Manager registers | **exist** in `notify_lists.php` |
| `thold_action`, `thold_device_down`, `thold_device_recovering` | Cacti plugin hooks | thold fires them | anyone | **exist**; unchanged, still fired |
| `alarmmanager_event_context` | Cacti plugin hook | Alarm Manager fires during ingestion | thold registers | **proposed** |
| `alarmmanager_acknowledge` | Cacti plugin hook | Alarm Manager registers | thold fires from its ack actions | **proposed** (wraps existing `alarmmanager_acknowledge()` in `includes/lifecycle.php`) |
| `thold_alarm_acknowledged` | Cacti plugin hook | thold registers | Alarm Manager fires when ack/unack happens in its UI | **proposed** |
| `thold_notify_list_lookup` | Cacti plugin hook | thold registers | Alarm Manager list editor and routing (list names, To/BCC) | **proposed** |
| `thold_notify_dispatch()` | thold function | thold | thold evaluation and device paths | **proposed** |
| `credentials_get()` | function in the Credentials plugin | Credentials plugin | Alarm Manager delivery worker and replication | **exists** |
| `credentials_save()`, `credentials_types`, `credentials_in_use`, `credentials_changed` | function and hooks in the Credentials plugin | Credentials plugin | Alarm Manager | **proposed** (section 7.4) |

All proposed hooks are no-ops when the other plugin is absent, so neither plugin depends on the other.

---

## 4. Changes in Thold

### T1. One notification seam

Add `thold_notify_dispatch(array $event): void` to `includes/notify.php`. It builds the normalized event once
and decides between Alarm Manager and the legacy path.

Call it **once per notification transition**, at the point where an evaluator has decided to notify and
**before** any email-recipient guard, so lists with only chat or SMS targets (no To address) still notify.
Not every path goes through `thold_mail_notification()`, so every send site is covered:

| File | Today | With the seam |
|---|---|---|
| `includes/evaluate_hilow.php` | direct `thold_mail()` for alert, warning, alert-to-warning and restoral; `thold_mail_notification()` for some warnings; `thold_command_execution()` | one `thold_notify_dispatch()` per transition |
| `includes/evaluate_baseline.php` | `thold_mail_notification()` and direct `thold_mail()` for warning lists; `thold_command_execution()` | same |
| `includes/evaluate_time.php` | `thold_mail_notification()` and direct `thold_mail()` for alert and warning lists; `thold_command_execution()` | same |
| `includes/polling.php` | `thold_mail(..., 'thold_dhost_mail')` and `thold_mail(..., 'thold_uhost_mail')` | dispatch with the device decision (T3) |

`thold_notify_dispatch()` then calls the existing `thold_mail_notification()`, `thold_mail()` and
`thold_command_execution()` as its **legacy** branches, each guarded by the per-channel decision (T2). The
empty-To check in `thold_mail_notification()` (`includes/evaluate.php`) applies only to that legacy email
branch, not to dispatch.

This also explains the #718 report that device-down alerts never reached Telegram: the workaround patched
only the threshold path.

Normalized event, built from existing helpers (`get_email_subject()`, `get_thold_alert_text()`,
`thold_replace_threshold_tags()`), so every existing replacement tag keeps working:

```php
$event = [
    'class'          => 'alert',          // alert | warning | restoral | device_down | device_up
    'realert'        => false,            // thold_breach_count_step()['ra']
    'thold'          => $thold_data,      // or [] for device events
    'host'           => $h,
    'subject'        => $subject,
    'html'           => $message,             // rendered HTML body, <GRAPH> placement kept
    'text'           => strip_tags(...),      // plain-text alternative
    'lists'          => [$thold_data['notify_alert']],   // plus notify_warning when configured
    'recipients'     => ['to' => $to, 'bcc' => $bcc],    // get_thold_emails() result, legacy extras included
    'format_file'    => $format_file,
    'graphs'         => [thold_event_graph($thold_data)],   // see below
    'suppressed'     => $maint_dev,
];
```

`thold_data.graph_timespan` is a Cacti graph-timespan **preset id** (`GT_*` in `include/global_constants.php`;
the default 7 is `GT_LAST_DAY`), not a number of days. `thold_mail()` already resolves it with
`get_timespan()`. The event therefore carries both the preset and the bounds resolved when the event is
built:

```php
function thold_event_graph(array $thold_data): array {
    $timespan = [];
    get_timespan($timespan, time(), (int) $thold_data['graph_timespan'], read_user_setting('first_weekdayid'));

    return [
        'local_graph_id' => (int) $thold_data['local_graph_id'],
        'timespan'       => (int) $thold_data['graph_timespan'],   // GT_* preset, for display
        'start'          => (int) $timespan['begin_now'],
        'end'            => (int) $timespan['end_now'],
    ];
}
```

### T2. Vendor and call the producer bridge

Copy `integrations/producer_bridge.php` from Alarm Manager into `includes/alarmmanager_bridge.php`
(the file is designed to be copied: it guards with `class_exists()` and does not include Alarm Manager files).

For threshold events, `thold_notify_dispatch()` calls:

```php
$decision = AlarmManagerProducerBridge::publish(
    'thold',                         // source
    (int) $thold['id'],              // resource
    (int) $thold['thold_template_id'],
    $identity,                       // stable across retries, see below
    [
        'transition'     => $transition,   // raised | updated | recovered
        'severity'       => $severity,     // alert: major, warning: warning, restoral: clear
        'repeat'         => $event['realert'],
        'fresh_raise'    => false,
        'occurred_at'    => gmdate('Y-m-d\TH:i:s\Z'),
        'device'         => ['id' => (int) $h['id'], 'hostname' => $h['hostname'], 'description' => $h['description'], 'tags' => []],
        'summary'        => $event['subject'],
        'details'        => $event['text'],
        'details_html'   => $event['html'],     // contract v2, see A1
        'rule_name'      => $thold['name_cache'],
        'rule_type'      => 'thold',
        'metric_value'   => $thold['lastread'],
        'suppressed'     => $event['suppressed'],
    ]
);

// Decide each channel separately; never treat an exception or a failed publish as "send everything".
if (!AlarmManagerProducerBridge::owns($decision, 'email')) {
    thold_mail_notification(...);   // or the direct thold_mail() call at that site; unchanged legacy path
}

if (!AlarmManagerProducerBridge::owns($decision, 'script')) {
    thold_command_execution(...);   // unchanged legacy path
}
```

- `$identity` is `"{thold_id}:{class}:{lastchanged epoch}:{fail count}"` so a retried poller run produces
  the same receipt and cannot double-notify.
- Which channels Alarm Manager owns is decided by Alarm Manager's producer configuration
  (`plugin_alarmmanager_producer_config`, default, per template or per threshold). Thold has no setting
  for it.
- **Fallback is per channel, as returned by the bridge.** The bridge returns `legacy` (nothing owned) only
  when Alarm Manager is absent or disabled, or when it could not record a receipt. If the
  `alarmmanager_submit` hook throws **after** the receipt was committed, the bridge recovers the committed
  ownership from `plugin_alarmmanager_producer_receipts`. If even that read fails, it returns
  `status = 'ownership_unknown'` with the channels marked owned, and the pending receipt is delivered
  later by `cli/producers.php --retry-pending`. Thold must honour `owns()` in every case and must not send
  its own copy on `ownership_unknown`, otherwise the same alarm would be delivered twice.

### T3. Device events: defer to Alarm Manager when it owns them

Alarm Manager already captures confirmed device down and recovery from Cacti's host status and publishes
them as source `cacti_device`. To prevent double notification, the two device branches in `polling.php` ask
first:

```php
$decision = alarmmanager_device_bridge_decision($host, 'raised');   // 'recovered' for the up path

if (!alarmmanager_device_bridge_owns($decision, 'email')) {
    thold_mail($alert_email, ..., 'thold_dhost_mail');
}
```

`integrations/device_bridge.php` is loaded only when the file exists, using the same `is_file()` guard as
the bridge itself.

### T4. Provide list context to Alarm Manager (proposed hooks)

Register in `setup.php`:

```php
api_plugin_register_hook('thold', 'alarmmanager_event_context', 'thold_alarmmanager_event_context', 'includes/notify.php');
api_plugin_register_hook('thold', 'thold_notify_list_lookup',   'thold_notify_list_lookup',         'includes/notify.php');
api_plugin_register_hook('thold', 'thold_alarm_acknowledged',   'thold_alarm_acknowledged',         'includes/threshold_api.php');
```

- `thold_alarmmanager_event_context(array $event): array` adds, for `thold` and `cacti_device` sources:
  - `context.notification_lists`: `[{id, name, class: alert|warning|device}]`, resolved from `notify_alert`,
    `notify_warning`, `host.thold_send_email` and `host.thold_host_email`; disabled lists are omitted
    (`thold_notification_list_enabled()`);
  - `context.recipients`: `{to, bcc}` from `get_thold_emails()` or `get_thold_notification_emails()`;
  - `context.format_file`;
  - `graphs`: `[{local_graph_id, timespan, start, end, url}]` from `thold_event_graph()` (T1), where `url` is
    the existing `<URL>` link.
- `thold_notify_list_lookup(array $request): array` returns list id, name, enabled, To, BCC and format file,
  so Alarm Manager's tabs and routing do not read thold tables directly.

Doing this through a hook means Alarm Manager does not need to know thold's schema, and device events that
Alarm Manager produces itself still get the device's thold Notification List.

### T5. Acknowledgment, both ways

Thold stores "needs acknowledgment" as `thold_data.acknowledgment = 'on'` and clears it when acknowledged.

- In `thold_threshold_ack()`, `thold_threshold_suspend_ack()` and `thold_threshold_resume_ack()`
  (`includes/threshold_api.php`), fire:
  ```php
  api_plugin_hook_function('alarmmanager_acknowledge', [
      'source' => 'thold', 'alarm_key' => 'thold:' . (int) $id . ':', 'acknowledged' => true|false,
  ]);
  ```
  The payload names the alarm, not a stream hash. A stream key includes the poller that **produced**
  the event (`source|poller|resource|suffix|mode`), and thresholds are evaluated on the device's collector,
  not on the web node where the operator clicks Acknowledge. Alarm Manager therefore resolves the persisted
  stream identity (A7) instead of thold computing it.
- `thold_alarm_acknowledged(array $data)` handles the reverse: when an operator acknowledges a `thold`
  alarm in Alarm Manager, clear `thold_data.acknowledgment` for that threshold.

### T6. Notification Lists UI

- No change to the General, Devices, Thresholds or Templates tabs.
- Help text: "This list can also deliver to chat, SMS and incident tools when Alarm Manager is enabled."
- The new Destinations and Escalation tabs are provided by Alarm Manager through the existing
  `notify_list_tabs` and `notify_list_display` hooks (section 5, A4).
- Optional, for #118: an "Additional Notification Lists" multi-select on thresholds and templates, stored in a
  new join table `plugin_thold_threshold_lists (thold_id, list_id, class)`. `get_thold_emails()` and the
  event context include them.

### T7. What does not change in thold

- `thold_mail()`, format files, BCC, "send separately", text-only mail.
- `notification_queue`, the notify daemon, and all `thold_*_mail` and `thold_cmd` topics. They remain the
  delivery path whenever Alarm Manager does not own a channel.
- `repeat_alert`, `reset_ack`, `persist_ack`. When an Alarm Manager escalation policy governs the alarm,
  Alarm Manager ignores `reminder` events for that stream (A5), so thold does not need to know.
- Existing hooks `thold_action`, `thold_device_down` and `thold_device_recovering` still fire.
- Thold keeps working on MySQL, older PHP, and without Alarm Manager.

---

## 5. Changes in Alarm Manager

### A1. Event context hook and contract

During ingestion, before rule evaluation, call:

```php
$event = api_plugin_hook_function('alarmmanager_event_context', $event);
```

and accept these optional keys (validated and size-capped like the rest of the event):

| Key | Shape | Use |
|---|---|---|
| `context.notification_lists` | `[{id:int, name:string, class:string}]`, at most 16 | list routing (A3) |
| `context.recipients` | `{to:string, bcc:string}`, RFC 5322 addresses, at most 4 KB | email targets (A2) |
| `context.format_file` | file name in Cacti's `formats` directory | email wrapper (A2) |
| `details_html` | rendered HTML body, at most 64 KB, sanitized like other HTML mail; `<GRAPH>` placement kept | email body and inline graph placement (A2); `details` stays the plain-text alternative and the text for chat providers |
| `graphs` | `[{local_graph_id:int, timespan:int, start:int, end:int, url:string}]`, at most 4; `timespan` is the Cacti `GT_*` preset, `start`/`end` are epoch bounds resolved by the producer | images (A6) |

Bump the envelope to `contract_version: 2`; version 1 events stay valid. Store the extra keys with the event
so retries use exactly what was submitted. The producer bridge accepts `details_html` and `graphs` in
`publish()` input and carries them into the envelope, so producers do not have to rely only on the context
hook.

### A2. Email parity

Extend the `email` transport:
- **Recipients from event**: when the destination has "Use list recipients" set, take `to`/`bcc` from
  `context.recipients` or the list target, otherwise the destination `to`.
- BCC, format file wrapping (`reports_load_format_file()`, the same code thold uses), text-only option.
- The HTML body comes from `details_html` when present, so existing custom HTML bodies keep their layout;
  `details` is used for the text part and for text-only mail.
- Inline graph images where the HTML body contains `<GRAPH>` (rendered as in A6).
- Seed the built-in "Cacti Mailer" destination on install and upgrade.

### A3. List routing

New table:

```
plugin_alarmmanager_list_destinations
  list_id INT UNSIGNED, endpoint_id INT UNSIGNED,
  target VARCHAR(512) NOT NULL DEFAULT '',          -- chat id, channel id, phone numbers, '' = destination default
  events SET('alert','warning','restoral','device_down','device_up') NOT NULL,
  template_override TEXT NULL,                      -- same mapping format as rule template overrides
  enabled TINYINT NOT NULL DEFAULT 1,
  PRIMARY KEY (list_id, endpoint_id)
```

Routing: for each list in `context.notification_lists`, each enabled row whose `events` matches the
event's class produces a delivery **per target**, exactly as if a rule had matched. These appear in the
Events page as decision reason `list:<id>`. Explicit rules still run.

Deduplication is per **(event, destination, target)**, not per destination:
- Alarm Manager's schema already replaced the `event_endpoint` key with
  `UNIQUE (event_row_id, endpoint_id, recipient)` for Twilio recipient lists. List routing reuses that key,
  with `recipient` holding a stable hash of the normalized target (email address, chat ID, channel ID, phone
  number). The column grows if the current width cannot hold the hash.
- Two lists that share the Cacti Mailer or one Slack destination therefore both deliver, each to its own
  targets. The same target reached through two lists, or through a list and a rule, is delivered once.
- A rule match with no target override resolves to the destination's default target and deduplicates
  against list targets in the same way. The decision log records every list and rule that matched, so the
  history still explains why a delivery happened.

A rule can also match on notification list id (`match.notification_lists`). Each (delivery, target) keeps
its own record and retry, generalizing the existing Twilio per-recipient model to every provider.

### A4. Notification List tabs (registered on thold's existing hooks)

```php
api_plugin_register_hook('alarmmanager', 'notify_list_tabs',    'alarmmanager_notify_list_tabs',    'includes/thold_lists.php');
api_plugin_register_hook('alarmmanager', 'notify_list_display', 'alarmmanager_notify_list_display', 'includes/thold_lists.php');
```

- `alarmmanager_notify_list_tabs(array $tabs): array` adds `destinations` and `escalation`.
- `alarmmanager_notify_list_display(array $save)` renders the tab for `$save['current_tab']`. The forms post
  to `alarmmanager_admin.php` (Alarm Manager's CSRF, validation and realm), then return to
  `notify_lists.php?action=edit&id=…&tab=…`.
- Attaching an existing destination needs the "Alarm Manager Administration" realm, or a new narrower realm
  "Alarm Manager Attach Destinations". Credentials are never shown on these tabs.

### A5. Escalation

New tables:

```
plugin_alarmmanager_escalation_policies
  id, list_id INT UNSIGNED NULL, rule_id INT UNSIGNED NULL,
  stop_on_ack TINYINT DEFAULT 1, restoral_scope ENUM('notified','first_step') DEFAULT 'notified',
  respect_maintenance TINYINT DEFAULT 1, classes SET('alert','warning','device_down') NOT NULL

plugin_alarmmanager_escalation_steps
  policy_id, sequence, delay_minutes, target_type ENUM('list','endpoint'), target_id,
  repeat_minutes INT DEFAULT 0, repeat_max INT DEFAULT 0

plugin_alarmmanager_escalation_state
  stream_key, episode_id, policy_id, current_step, repeats_sent, next_action_at, PRIMARY KEY (stream_key, episode_id, policy_id)
```

Behaviour:
- On `raised`, open state for each matching policy and run step 1. Step 1 is the normal list delivery.
- A timer in the processing worker (and in `poller_bottom` when no daemon runs) selects
  `next_action_at <= now` joined to `plugin_alarmmanager_states` with `active = 1` and, when `stop_on_ack`,
  `acknowledged = 0`. It emits an internal `reminder` event carrying `context.escalation_step`, which goes
  through the normal routing and delivery pipeline, so retries, ledger and history work unchanged.
- `recovered` closes the state and notifies everyone who was notified in this episode (from the
  `deliveries` and `decisions` history), or only step 1 when `restoral_scope = first_step`.
- Maintenance schedules and the queue pause stop the timer without losing state.
- When a policy governs a stream, producer `reminder` events (from thold's `repeat_alert`) for that stream are
  recorded but not delivered, with decision reason `escalation_policy`.

### A6. Graph images

Render at delivery time on the collector that delivers, so events stay small and a retry renders again.
The time range is the one the producer resolved (`start`/`end`), so a `GT_LAST_DAY` preset renders one day,
exactly as thold's email does today:

```php
$png = rrdtool_function_graph($graph['local_graph_id'], 0, [
    'graph_start' => $graph['start'], 'graph_end' => $graph['end'],
    'image_format' => 'png', 'graph_theme' => 'modern', 'output_flag' => RRDTOOL_OUTPUT_STDOUT, 'disable_cache' => true,
], '');
```

When an event has only `timespan` (no bounds), Alarm Manager resolves it with Cacti's `get_timespan()`
relative to `occurred_at`; it never treats the preset as a number of days.

A per-destination setting **Send graphs: Upload / Link only / None** (default *Link only* for new
destinations, because uploading sends graph data to a third party).

| Provider | Upload |
|---|---|
| Email | inline `cid:` attachment where the body has `<GRAPH>` |
| Telegram | `sendPhoto` multipart with caption (1024 chars; longer text is sent as a follow-up `sendMessage`) |
| Slack | `files.getUploadURLExternal` then `files.completeUploadExternal` with `channel_id` and `initial_comment` (needs the `files:write` scope; `files.upload` was retired on 2025-11-12) |
| Teams (Workflows) | Adaptive Card `Image` element by URL only; no upload |
| Webhook / REST | `{{graph.url}}` and optional `{{graph.png_base64}}` mapping fields |
| Twilio, PagerDuty, ServiceNow | link only |

### A7. Acknowledgment hooks

```php
api_plugin_register_hook('alarmmanager', 'alarmmanager_acknowledge', 'alarmmanager_acknowledge_source', 'includes/lifecycle.php');
```

`alarmmanager_acknowledge_source(array $data)` does **not** recompute a stream key, because the key includes
the producing poller and the acknowledging web node is usually a different poller. It resolves the
persisted identity instead:

```sql
SELECT DISTINCT e.stream_key
FROM plugin_alarmmanager_events AS e
INNER JOIN plugin_alarmmanager_states AS s
ON s.stream_key = e.stream_key
WHERE e.source = ?
AND e.alarm_key = ?
AND s.active = 1
```

`alarm_key` (`thold:<id>:`) is the same on every poller, and events keep `source_instance` and `stream_key`
as recorded when they were produced. Each matching active stream is passed to the existing
`alarmmanager_acknowledge()`, so escalation stops wherever the threshold was evaluated. When an
acknowledgment is made in Alarm Manager's own UI for a `thold` stream, fire
`api_plugin_hook_function('thold_alarm_acknowledged', ['alarm_key' => …, 'resource_id' => …, 'acknowledged' => …])`.

---

## 6. Security

- Credentials stay in Alarm Manager's encrypted store, or in the Credentials plugin when a destination
  references one (section 7). Either way they are resolved only immediately before sending and never appear
  in events, list tabs, exports or thold's `notification_queue`. Thold never handles a destination secret.
- List targets (chat IDs, phone numbers, addresses) are not secrets but are validated per provider.
- Webhook URLs: `https` by default, no redirects, timeouts, TLS verification (Alarm Manager already does this).
- Text from devices and thresholds is escaped per provider: Telegram HTML subset, Slack mrkdwn, Adaptive Card
  JSON, JSON-escaped webhook mappings.
- Graph upload to third parties is opt-in per destination (A6).
- The list tabs keep Alarm Manager's realm checks; editing a list does not grant access to credentials.

---

## 7. Credentials plugin as the secret store

[plugin_credentials](https://github.com/Cacti/plugin_credentials) (v1.1, no published release yet) is a
general credential store for Cacti. When it is installed and enabled, Alarm Manager destinations should be able to
**reference** a credential instead of holding their own copy. This changes where the encrypted secret lives,
not how delivery works.

### 7.1 What the Credentials plugin provides today

| Feature | Detail |
|---|---|
| Storage | `credentials` table: `name`, `type`, `provider_id`, `user_id`, `enabled`, `properties` (JSON) |
| Encryption | Secret fields are encrypted with Cacti core `cacti_encrypt_secret()`: AES-256-GCM with the per-install `secret_encryption_key` in the `settings` table (core 1.2.32+, polyfilled for 1.2.29-1.2.31) |
| External vaults | Per credential, secrets can be **references** resolved at use time from HashiCorp Vault, OpenBao, AWS Secrets Manager, Azure Key Vault, GCP Secret Manager or CyberArk Conjur. A provider failure fails closed (`false`) and is logged |
| Consumer API | `credentials_get(int $id)` returns metadata and a `fields` map with secrets already decrypted or resolved, cached per request |
| Types relevant here | `bearer_token` (token, header name), `api_key` (key, header or query, parameter name), `http_basic` and `userpass` (username, password), `oauth2_client`, `snmp_community`, `snmpv3`, `tls_client_cert` |
| Access | Gated by Cacti's Users/Groups permission |
| Not provided | Replication to remote collectors (no `replicate_out` hook; `remote_collect:0`), a write API for other plugins, a "where used" check, plugin-registered types, a secret-URL type, a multi-header type |

### 7.2 How the stored secret changes

| | Alarm Manager store (today) | Credentials plugin, local | Credentials plugin, external provider |
|---|---|---|---|
| Table | `plugin_alarmmanager_credentials` (one row per endpoint) | `credentials.properties` | `credentials.properties` holds a **reference** such as `alerts/slack#token` |
| Cipher | AES-256-GCM, `am1:` prefix | AES-256-GCM (core format) | none in Cacti; the vault holds it |
| Key | `alarmmanager_key` in `settings_user` (user 1), plugin-specific | core `secret_encryption_key` in `settings`, shared by every core and plugin secret | the provider's own credentials, encrypted with the core key |
| Binding | Additional authenticated data `alarmmanager:credential:v1:<endpoint_id>`, so a ciphertext cannot be moved to another endpoint | none; one credential can serve many destinations | n/a |
| Rotation | `cli/credentials.php --rotate`, backup and restore | no core tool for rotating `secret_encryption_key` | rotate in the vault; Cacti sees the new value on the next resolve |
| Reuse | one secret per endpoint | one credential, many destinations (and other plugins) | same |
| Remote collectors | Alarm Manager's own encrypted provisioning and replication | **not replicated** by the Credentials plugin | collector would need the plugin, provider configuration and network access to the vault |

Two consequences to call out:

1. **The core key reaches every collector.** Cacti's `replicate_out()` copies the `settings` table, including
   `secret_encryption_key`, to remote pollers. Anything encrypted with the core key can be decrypted on any
   collector that has the ciphertext. Alarm Manager's plugin key is separate, and collectors receive only
   the credentials of the destinations they deliver.
2. **The collector gap.** Alarm Manager delivers on the collector that owns the device, but the `credentials`
   table never reaches collectors, so `credentials_get()` would return `false` there.

### 7.3 Proposed integration (Alarm Manager changes A8)

Add a credential **source** to each destination:

```
plugin_alarmmanager_endpoints
  + credential_source ENUM('local','credentials') NOT NULL DEFAULT 'local'
  + credential_id     INT UNSIGNED NOT NULL DEFAULT 0      -- credentials.id when source = credentials
```

- The destination editor shows **Credential: [Stored here | Use Credential: ▼]** only when the Credentials
  plugin is enabled. The list offers only types compatible with the provider (table below).
- Resolution happens in the delivery worker, at the same point Alarm Manager attaches secrets today
  (`alarmmanager_provider_request()`, after preview generation). `credentials_get()` is mapped to Alarm
  Manager's existing credential record shape, so the transports do not change:

| Credentials type | Alarm Manager record | Providers |
|---|---|---|
| `bearer_token` | `headers[header_name] = 'Bearer ' . token`, or `provider_token` for token-in-URL providers | Slack, Telegram, PagerDuty, generic REST |
| `http_basic`, `userpass` | `basic {username, password}` | Twilio (SID and secret), ServiceNow, REST |
| `api_key` (header) | `headers[param_name] = key` | REST, webhook |
| `snmp_community`, `snmpv3` | `snmp {community | auth_passphrase, priv_passphrase}` | SNMP trap |
| `oauth2_client` | Later: Alarm Manager fetches and caches an access token | REST |
| *(new)* `secret_url` | `teams_webhook_url`, or the full URL for Slack or Discord incoming webhooks | Teams Workflows, chat webhooks |
| *(new)* `http_headers` | `headers{...}` (up to 32) | custom REST |

- `api_key` with query placement is refused, because Alarm Manager never puts secrets in URLs except where a
  provider requires it (Telegram bot path).
- A credential that is disabled, deleted, or cannot be resolved makes the attempt fail as **retry** with code
  `credential_unavailable` and raises Alarm Manager's existing admin alert. Alarm Manager never falls back
  to an older local copy.

**Collectors:** for Cacti 1.2.x, the main poller resolves `credentials_get()` while building the replication
or provisioning bundle (`alarmmanager_replication_configuration()`). It then ships the resolved record through
Alarm Manager's existing channel, where the collector re-encrypts it with its own `alarmmanager_key` as a
cache. The plugin key and the per-endpoint binding therefore stay in place on collectors. Rotating a
credential or a vault secret triggers re-replication (see `credentials_changed` below). Collectors that
resolve directly from the vault are a later step, once the Credentials plugin supports remote collectors.

### 7.4 Changes requested in the Credentials plugin

| Addition | Purpose |
|---|---|
| Types `secret_url` and `http_headers` | Cover Teams Workflow URLs, Slack and Discord incoming webhooks, and multi-header APIs |
| Hook `credentials_types` (filter on `credentials_types()`) | Let plugins register types without patching the Credentials plugin |
| Function `credentials_save(array $credential): int\|false` | Programmatic create and update, so Alarm Manager can migrate secrets (7.5) without going through the UI |
| Hook `credentials_in_use` | Consumers report references, so a credential in use cannot be deleted, disabled or retyped without a warning, and uninstall warns about dependants |
| Hook `credentials_changed` (id, action) | Alarm Manager re-replicates affected destinations to collectors |
| Optional: an owner or realm filter for selectable credentials | Alarm Manager administrators see only credentials they are allowed to use |

### 7.5 Upgrade path for plugin_alarmmanager

The Credentials plugin stays a **soft** dependency: Alarm Manager must install, upgrade and deliver without it.

1. **Schema upgrade** (next schema version): add `credential_source` and `credential_id` with defaults
   `local` and `0`. Existing destinations are unchanged and keep working.
2. **Opt-in migration, per destination or in bulk:**
   `cli/credentials.php --migrate-to-credentials [--endpoint=N] [--dry-run]`, plus a "Move to Credentials"
   action on the destination page.
   - Decrypt the `am1:` record with `alarmmanager_key`, map it to a type (7.3), and create the credential
     with `credentials_save()`. It is named `Alarm Manager: <endpoint name>` and encrypted by the core key, or
     stored as a reference when the operator picks a vault provider.
   - Verify with `credentials_get()` that the round trip yields the same record, then switch the endpoint to
     `credential_source = 'credentials'` in one transaction.
   - Keep the old `plugin_alarmmanager_credentials` row until `--purge-local` or a successful test send, so
     the step can be reversed.
   - Records that cannot be mapped stay local and are reported, for example custom header sets before
     `http_headers` exists, or Teams URLs before `secret_url` exists.
3. **Configuration export and import:** export the reference as credential **name and type**, never the id
   or value. Import resolves by name and leaves the destination disabled when no match exists.
4. **Backups:** document that installations using references must back up **both** `alarmmanager_key`
   (`settings_user`) and `secret_encryption_key` (`settings`). Alarm Manager's key rotation applies only to
   destinations still stored locally.
5. **Rollback:** `--migrate-to-local --endpoint=N` copies the resolved credential back into
   `plugin_alarmmanager_credentials` and resets the source. Disabling or removing the Credentials plugin
   surfaces `credential_unavailable` on affected destinations rather than silently dropping them.
6. **Collectors:** no collector-side upgrade beyond the normal Alarm Manager schema step, because collectors
   continue to receive resolved records through Alarm Manager's replication (7.3).

### 7.6 Effect on thold

None. Thold never stores or reads destination secrets in this design; its only credential is Cacti's SMTP
configuration, which stays in core. Notification Lists hold only targets (addresses, chat IDs, channel IDs,
phone numbers), and those are not secrets.

---

## 8. Compatibility and fallback

| Situation | Result |
|---|---|
| Alarm Manager not installed or disabled | Thold behaves exactly as today. |
| Alarm Manager installed but producer config leaves thold `legacy` | Alarm Manager records history if configured; thold still sends. |
| Alarm Manager owns `email` for thold | Thold skips `thold_mail()` for that event; Alarm Manager sends to the list's To/BCC with format file and graph. |
| Alarm Manager fails during `publish()` before a receipt is recorded | Bridge returns `legacy`; thold sends. |
| Alarm Manager hook throws after the receipt was committed | Bridge returns the committed per-channel decision; thold sends only the channels not owned. |
| Ownership cannot be read back (`ownership_unknown`) | Channels are treated as owned; thold does not send; `cli/producers.php --retry-pending` delivers the pending receipt. |
| MySQL, PHP older than 8.2, or non-Linux | Alarm Manager cannot be installed; thold behaves as today. |
| Alarm Manager removed later | Bridge finds no plugin and returns `legacy`. Lists, To/BCC and assignments are untouched because they never moved. |
| Credentials plugin not installed | Destinations use Alarm Manager's own store, as today. |
| Credentials plugin removed while referenced | Affected destinations fail with `credential_unavailable` and an admin alert; `--migrate-to-local` restores them. |

---

## 9. Delivery plan

| Phase | Thold | Alarm Manager | Outcome |
|---|---|---|---|
| 1 | T1 seam, T2 bridge for thresholds, T3 device decision | A1 context hook and contract v2 | Thold alarms reach every existing Alarm Manager destination, device events are not doubled |
| 2 | T4 context and lookup hooks | A2 email parity, A3 list routing, A4 list tabs, A6 graphs | Lists drive chat, SMS and incident tools; #718 solved including images |
| 3 | T5 ack hooks | A5 escalation, A7 ack hooks | Escalation and two-way acknowledgment |
| 4 | T6 additional lists (#118) | Site and criticality matching (#31), Cacti core move (cacti#2840, #7781) | Long-term architecture |
| Any time after 1 | none | A8 credential references and migration; needs the 7.4 additions in the Credentials plugin | One credential store with optional vault backing |

Each phase ships independently. Thold changes are guarded so that thold releases do not have to wait for
Alarm Manager releases.

---

## 10. Testing

Thold:
- Unit: `thold_notify_dispatch()` with the bridge stubbed for `legacy`, owned `email`, owned `script`,
  committed-then-thrown and `ownership_unknown`, checking that no channel is sent twice; identity stability
  across a repeated poller run.
- Every send site in `evaluate_hilow.php`, `evaluate_baseline.php`, `evaluate_time.php` and `polling.php`
  dispatches exactly once per transition, including a list with chat targets and no To address.
- `thold_event_graph()` resolves `GT_LAST_DAY` (7) to one day, not seven.
- Behaviour tier: device down and up do not send twice when Alarm Manager owns devices; email-only output is
  byte-for-byte identical with Alarm Manager absent.
- Hook handlers: context for each list combination (alert only, warning, device global, device list, both,
  disabled list).

Alarm Manager:
- Contract v2 validation, size limits and v1 compatibility.
- List routing deduplicated per (event, destination, target) against rules and other lists; two lists
  sharing one destination both deliver; per-target delivery records and retries.
- Contract v2 `details_html` is used for the HTML part and keeps `<GRAPH>` placement; graphs render the
  producer's `start`/`end`.
- Acknowledgment from a web node resolves streams produced on a remote collector by `alarm_key`.
- Escalation: step timing, stop on ack, stop on recovery, maintenance pause, restoral audience, producer
  `reminder` suppression.
- Graph rendering per provider with the HTTP layer stubbed; Slack two-step upload; Telegram caption limit.
- Email parity against thold's current output for BCC, format files and inline graphs.
- Credential references: mapping for each type, `credential_unavailable` retry and alert, migration
  round trip and rollback, export by name, collector replication of resolved records, and no secret in
  previews or logs.

---

## 11. Open questions

1. Should list routing (A3) be implicit, or should a list only take effect through a rule that names it?
2. Escalation timing in minutes (proposed) or poller cycles, as `repeat_alert` uses today?
3. Default for new destinations: graph **upload** or **link only**?
4. Should thold ship T6 (more than one list per threshold) or rely on escalation and list composition?
5. Does the narrower "Attach Destinations" realm justify its own permission?
6. Should Cacti core stop replicating `secret_encryption_key` to collectors that do not need it, or should
   the Credentials plugin gain its own key and replication? This decides whether collectors can ever resolve
   credentials directly (7.3).
7. Should Alarm Manager's local store eventually be retired in favour of the Credentials plugin, once that
   plugin is a first-class (or core) component?

---

## 12. Overarching direction: Credentials, Alarm Manager and Notification Lists in Cacti core

### 12.1 Merge the plugins with each other, or move both into core?

Neither plugin should absorb the other. Both should move into core as **two separate subsystems**, with
Alerts depending on Credentials and not the reverse.

| Option | Assessment |
|---|---|
| Credentials folded into Alarm Manager | **No.** Credentials are needed across Cacti: SNMP polling, SSH and device transports (cacti#8703), REST data queries (cacti#7351), ODBC data input (cacti#7297), SMTP, LDAP binds and webhooks. Tying them to the alerting subsystem would make polling depend on alerting. |
| Alarm Manager folded into Credentials | **No.** Unrelated concerns; it would only make the Credentials plugin larger. |
| Both in core, separate, Alerts consumes Credentials | **Yes.** Alarm Manager's own encrypted store (`plugin_alarmmanager_credentials`, `alarmmanager_key`) is retired; destinations reference core credentials, as section 7 proposes for the plugins. |

`develop` already has the foundations:

| Already in `develop` | Relevance |
|---|---|
| `cacti_encrypt_secret()` / `cacti_decrypt_secret()` (`lib/auth.php`), AES-256-GCM with `secret_encryption_key` (cacti#8074) | Same format the Credentials plugin writes, so its ciphertext needs **no re-encryption** on adoption |
| Symfony Notifier API: `api_notification_send()`, `api_notification_channels()`, `CactiEmailChannel`, `CactiRecipient` and the `notification_channels` hook (cacti#7775, #7782) | The core delivery abstraction. Alarm Manager's transports become Notifier channels instead of a parallel transport layer |
| Core Reports already reads `plugin_notification_lists` (`lib/reports.php`, `lib/html_reports.php`) | Notification Lists are already treated as shared; moving them into core formalizes it |
| `lib/snmp.php` caches SNMP auth in an encrypted `SharedCache('snmp_auth')` (cacti#8174) | A ready place to keep resolved SNMP credentials during a poller run |
| Monitor merge plan (cacti#7781): event stream, transports as plugins, escalation | Alerts is the alerting and transport half of that plan; Monitor's device events are another producer |
| `$plugins_integrated` (`include/plugins.php`) and `Installer::disableInvalidPlugins()` | The mechanism already used for `snmpagent`, `nectar` (now Reports), `aggregate`, `autom8` (now Automation), `domains`, `ugroup`, `boost`, `dsstats` and others |

No `credentials`, `notification_lists` or `alert*` tables exist in `develop` today, so there are no name
collisions.

### 12.2 Target architecture in core

```
              ┌────────────────────────────── Cacti core (develop / 1.3) ──────────────────────────────┐
              │                                                                                       │
 Thold ──┐    │  Notification Lists  ──►  Alerts (from Alarm Manager)  ──►  api_notification_send()   │
 Syslog ─┼──► │  (who)                    events, rules, state, ack,        Symfony Notifier          │
 Monitor ┘    │                           escalation, queue, retries        email + chat + SMS        │
 Device       │                                    │                         channels                 │
 status ─────►│                                    ▼                                                  │
              │  Credentials  ◄── SNMP (devices, templates, automation, SNMP agent managers)           │
              │  (secrets, external vaults)  ◄── SMTP, LDAP, SSH, REST and ODBC data input            │
              └───────────────────────────────────────────────────────────────────────────────────────┘
```

| Subsystem | Comes from | Core names (proposed) | Console location |
|---|---|---|---|
| Credentials and Secret Providers | plugin_credentials | tables `credentials`, `credential_providers` (unchanged), `lib/credentials.php`, `credentials.php`, `credential_providers.php` | Configuration > Credentials; Secret Providers. New realm "Manage Credentials" instead of reusing Users/Groups |
| Notification Lists | thold | `notification_lists` (renamed from `plugin_notification_lists`), `notification_list_destinations` | Configuration > Notification Lists |
| Alerts | plugin_alarmmanager | `alerts_*` tables (renamed from `plugin_alarmmanager_*`), `lib/api_alerts.php`, `alerts.php`, `alert_destinations.php`, `alert_rules.php` | Console > Alerts; Configuration > Alert Destinations, Alert Rules |

Alarm Manager's provider presets become Symfony Notifier channels registered in `api_notification_channels()`,
reusing Symfony's maintained bridges where they fit (Slack, Telegram, Microsoft Teams, Discord, Twilio)
through Composer. Cacti-specific behaviour (graph upload, format files, idempotency keys, rate limits) wraps
those channels. Alerts' durable processing and delivery queue should be built on the core queue API proposed
in cacti#7790 (leases, retries, dead letters) rather than carrying Alarm Manager's own queue tables into
core. It stays in front of Notifier, because Notifier itself is synchronous.

### 12.3 SNMP credentials in core Credentials

Folding SNMP into Credentials gives Cacti one way to store any secret. Today SNMP secrets are plaintext in
`host`, `poller_item`, `automation_devices`, `automation_snmp_items` and `snmpagent_managers`, and repeated
per device. `host.snmp_password` is `varchar(50)`, too small for ciphertext, so the design references a
credential instead of encrypting columns in place.

Credentials types already match the device fields:

| Credentials type and field | `host` column |
|---|---|
| `snmp_community.snmp_version`, `community` | `snmp_version`, `snmp_community` |
| `snmpv3.sec_name` | `snmp_username` |
| `snmpv3.auth_protocol`, `auth_passphrase` | `snmp_auth_protocol`, `snmp_password` |
| `snmpv3.priv_protocol`, `priv_passphrase` | `snmp_priv_protocol`, `snmp_priv_passphrase` |
| `snmpv3.context`, `engine_id` | `snmp_context`, `snmp_engine_id` |

Port, timeout, retries, bulk settings and options stay on the device: they are transport settings, not
secrets.

**Phase S1: single source of truth, no poller change.**
- Add `snmp_credential_id` to `host`, `host_template`, `automation_snmp_items` and `snmpagent_managers`.
  The device form offers **SNMP Credential: [Inline | named credential ▼]**.
- When a credential is saved, core resolves it and writes the values into the existing `host` columns
  (and `poller_item` through the normal poller cache rebuild) for every device that references it. Spine,
  `cmd.php` and remote collectors keep reading the columns they read today, so **spine needs no change**.
- Changing one community string or SNMPv3 passphrase updates every device that uses it. This is the main
  operational gain.
- External vault credentials are resolved when the cache is rebuilt and on a schedule ("refresh SNMP
  credentials" in `poller_maintenance.php`).

**Phase S2: encrypted at rest.**
- `poller_item` and `host` store `snmp_credential_id` and clear the plaintext columns. `cmd.php` and the
  SNMP library resolve through `credentials_get()` into the existing encrypted `SharedCache('snmp_auth')`
  once per poller run.
- Spine gains AES-256-GCM decryption (OpenSSL is already linked) and reads `credentials` directly, or
  receives resolved values from `cmd.php` on a pipe; the choice is open for the spine maintainers.
- Remote collectors: `credentials` (ciphertext) is replicated with the other configuration tables. Because
  `secret_encryption_key` is already replicated in `settings` (section 7.2), collectors can decrypt. A
  follow-up should move the key out of the replicated `settings` table into a per-installation file or
  `config.php` entry, and distribute it to collectors as part of collector registration.

### 12.4 Upgrade path, following the earlier plugin integrations

Cacti has done this repeatedly (1.0.0 adopted `snmpagent`, `domains`, `nectar`, `aggregate` and `autom8`;
see `install/upgrades/1_0_0.php`). The same pattern applies:

1. **Mark the plugins integrated.** Add `credentials` and `alarmmanager` to `$plugins_integrated` in
   `include/plugins.php`. On upgrade, `Installer::disableInvalidPlugins()` removes their hooks and realms,
   logs "Removing ... as it is now integrated with Cacti", and deletes the `plugin_config` row. Plugin files
   left in `plugins/` are ignored.
2. **Adopt the tables** in the `install/upgrades/1_3_x.php` step:
   - Credentials: `credentials` and `credential_providers` keep their names and ciphertext format.
     Nothing is renamed or re-encrypted. Add the "Manage Credentials" realm and grant it to users and
     groups that had Users/Groups permission, so access is unchanged.
   - Notification Lists: `db_install_rename_table('plugin_notification_lists', 'notification_lists')`. Core
     Reports is updated to the new name in the same release.
   - Alerts: `db_install_rename_table('plugin_alarmmanager_<x>', 'alerts_<x>')` for each table, drop and
     recreate its replication triggers under the new names, and rename settings with
     `UPDATE settings SET name = REPLACE(name, 'alarmmanager_', 'alerts_')`, as was done for `nectar`.
   - Fresh installs create all of these from `cacti.sql`.
3. **Move Alarm Manager secrets into Credentials during the upgrade.** For each
   `plugin_alarmmanager_credentials` row, decrypt with `alarmmanager_key` (from `settings_user`, user 1),
   create a core credential of the mapped type (section 7.3), and set the destination's `credential_id`.
   - If the key is missing or a record cannot be mapped, leave that destination **disabled**, log it, and
     keep the old row. Never fail the whole upgrade over one destination.
   - Remove `alarmmanager_key` only when every row has been moved.
4. **Migrate SNMP into Credentials (phase S1)** in the same upgrade, or a later one:
   - Find distinct SNMP tuples across `host` and `automation_snmp_items`. Create one credential per tuple,
     named for example "SNMP v2c (42 devices)" or "SNMPv3 netops (210 devices)", and set
     `snmp_credential_id`.
   - Nothing is cleared, so the step is reversible.
   - Large installs are handled in batches with the installer's progress reporting.
5. **Keep plugin APIs working for other plugins.**
   - Core registers the `alarmmanager_submit` hook name and keeps `credentials_get()` as core functions.
   - The producer bridge's `api_plugin_is_enabled('alarmmanager')` check is false once the plugin is
     integrated. It must also accept `function_exists('alerts_submit')`. Ship that bridge change in the
     plugin releases **before** the core release, so thold and syslog installs already carry it.
   - Thold detects core Notification Lists (`db_table_exists('notification_lists')`) and uses them;
     otherwise it keeps its own table on Cacti 1.2.x.
6. **Remote collectors** upgrade through the normal Cacti collector upgrade. Core configuration
   replication replaces Alarm Manager's own `replicate_out` and sync tables, which the upgrade drops after
   moving pending work.
7. **Queue continuity:** the upgrade pauses delivery (`alarmmanager_notifications_paused`, renamed),
   renames the tables with pending deliveries intact, and resumes after the first successful core poller
   run. Nothing is lost or replayed.

### 12.5 Cacti 1.2.x and the plugins

- On 1.2.x, `plugin_credentials`, `plugin_alarmmanager` and thold's Notification Lists remain plugins, as
  described in sections 3-7.
- Their schemas are kept forward-compatible with the core tables, so the 1.2.x-to-1.3 upgrade is an
  adoption (renames and a credential move), not a data conversion.
- After 1.3 ships, the plugins get only security fixes on 1.2.x; their repositories note that 1.3 includes
  them.

### 12.6 Requirements to settle before the merge

| Item | Why |
|---|---|
| Alarm Manager supports only MariaDB 10.11+ and needs Linux `setsid` | Core 1.3 must run on the databases and platforms it supports, so MariaDB-only SQL and the `setsid` child process need portable replacements (Symfony Process is already a core dependency) |
| Alarm Manager has its own daemon and systemd unit | Reconcile with core's poller and service model (`service/`), as the Monitor merge does (cacti#7781) |
| Two crypto formats (`am1:` with per-endpoint binding, and core) | Core keeps one format; decide whether to add optional additional authenticated data to `cacti_encrypt_secret()` for row binding |
| Credentials access currently reuses Users/Groups | A dedicated realm, plus "use" versus "manage" separation, so an SNMP operator can pick a credential without seeing its value |
| Credential "where used" | Required before SNMP depends on it; deleting a credential must be blocked while devices reference it |

### 12.7 Proposed order on `develop`

| Step | Content | Depends on |
|---|---|---|
| C1 | Credentials into core: tables, pages, realm, `credentials_get()`, providers, `$plugins_integrated` | none |
| C2 | SNMP phase S1: `snmp_credential_id`, upgrade deduplication, materialized columns | C1 |
| N1 | Notification Lists into core (rename, Reports updated, thold detects core lists) | none |
| A1 | Alerts into core on the Notifier API, destinations referencing Credentials, upgrade from Alarm Manager | C1, N1 |
| A2 | Escalation, graph upload and list routing (sections 5 A3-A6) as core features; Monitor events as a producer (cacti#7781) | A1 |
| C3 | SNMP phase S2: encrypted at rest, spine support, key handling for collectors | C2 |

Open questions for this section:
1. Should the core subsystem be called **Alerts** (as suggested in thold#31) or keep **Alarm Manager**?
2. Phase S1 keeps plaintext SNMP columns for compatibility. Is that acceptable for 1.3.0, with S2 in a later
   1.3.x?
3. Should Alerts adopt Symfony's provider bridges, or keep Alarm Manager's own HTTP presets, which already
   handle idempotency and `Retry-After`?

### 12.8 Pull requests in Cacti core that this project builds on

These are the Cacti core pull requests the core migration depends on. State is as of 2026-12-05; "Needed by"
refers to the steps in 12.7.

**Merged into `develop`:**

| PR | Title | What it provides | Needed by |
|---|---|---|---|
| [#7190](https://github.com/Cacti/cacti/pull/7190) | refactor(mail): replace PHPMailer with Symfony Mailer | `lib/CactiMailerTransport.php`; the mail transport behind `CactiEmailChannel` and the Cacti Mailer destination | N1, A1 |
| [#7775](https://github.com/Cacti/cacti/pull/7775) | Add plugin-extensible notification API | `api_notification_send()`, `api_notification_channels()`, the `notification_channels` hook, `CactiNotification`, `CactiEmailChannel`, `CactiRecipient`, `symfony/notifier` | A1 (Alerts transports become Notifier channels) |
| [#7782](https://github.com/Cacti/cacti/pull/7782) | Let one notification address several recipients | Several To/BCC recipients per notification, needed for list recipients | N1, A1 |
| [#7791](https://github.com/Cacti/cacti/pull/7791) | Restore notification coverage and workflow policy gates | Test coverage for the notification API | A1 |
| [#8074](https://github.com/Cacti/cacti/pull/8074) | feat(login_providers): ... encrypted storage | `cacti_encrypt_secret()` / `cacti_decrypt_secret()` and `secret_encryption_key` (`lib/auth.php`), the format the Credentials plugin already writes | C1 |
| [#8174](https://github.com/Cacti/cacti/pull/8174) | Port #8166 SNMP credential cache + procedural SNMPv3 to develop | Encrypted `SharedCache('snmp_auth')` in `lib/cache.php` and `lib/snmp.php`, used to hold resolved SNMP credentials during a poller run | C2, C3 |
| a791a0845, 5718609d5, 22180140a (direct commits, January 2025) | Allow Reports to be sent to a Notification List, plus QA fixes | Core Reports reads `plugin_notification_lists`; the reason N1 also updates Reports | N1 |

**Merged into `1.2.x` (the 1.2.x side of the same work):**

| PR | Title | Relevance |
|---|---|---|
| [#8166](https://github.com/Cacti/cacti/pull/8166) | Script-server SNMP scaling: shared auth cache, ... SNMPv3 procedural path | Brings the core secret functions and the encrypted SNMP auth cache to 1.2.x (1.2.32), which the Credentials plugin uses instead of its polyfill |
| [#8171](https://github.com/Cacti/cacti/pull/8171), [#8172](https://github.com/Cacti/cacti/pull/8172) | SNMPv3 Net-SNMP fallback; retire the vendored phpsnmp | Follow-ups ported to `develop` in #8174 |

**Open against `develop`, to merge before or alongside the steps named:**

| PR | Title | Why it matters | Needed by |
|---|---|---|---|
| [#7790](https://github.com/Cacti/cacti/pull/7790) | feat(queue): add pluggable queue API | A durable database queue with leases, retries, dead letters and administrative commands. Alerts should use it for processing and delivery jobs instead of carrying Alarm Manager's own `jobs`/`deliveries` queue into core | A1 |
| [#8726](https://github.com/Cacti/cacti/pull/8726) | fix(forms): do not render stored secrets into settings forms | The `secret` form flag and `form_secret_value()` (blank keeps, typed replaces, checkbox clears). Core Credentials and the Alerts destination editor should use it rather than their own masking code | C1, A1 |
| [#9283](https://github.com/Cacti/cacti/pull/9283) | feat(lock): replace Symfony Lock with Cacti's own lock component | Locks for running the Alerts workers and escalation timer inside core's process model without Alarm Manager's separate daemon locking | A1, A2 |

**Not yet raised as pull requests:** core Credentials (C1), SNMP phase S1 (C2), Notification Lists in core (N1),
Alerts (A1/A2) and SNMP phase S2 (C3). Related open issues: Cacti/cacti#2840 (more transports),
Cacti/cacti#7781 (Monitor merge into core), Cacti/cacti#8703 (shared device transport library),
Cacti/cacti#7351 (REST data queries) and Cacti/cacti#7297 (ODBC data input). The last three are further
consumers of core Credentials.

**Plugin pull requests already merged that the plugin-side design (sections 4-7) relies on:**

| PR | Relevance |
|---|---|
| Cacti/plugin_alarmmanager [#1](https://github.com/Cacti/plugin_alarmmanager/pull/1) | Teams Workflows preset (section 5 A6) |
| Cacti/plugin_alarmmanager [#4](https://github.com/Cacti/plugin_alarmmanager/pull/4) | `admin_alert` hook, used for `credential_unavailable` alerts (section 7.3) |
| Cacti/plugin_alarmmanager [#8](https://github.com/Cacti/plugin_alarmmanager/pull/8) | Per-recipient deliveries and the `(event_row_id, endpoint_id, recipient)` key that list routing reuses (section 5 A3) |
| Cacti/plugin_alarmmanager [#35](https://github.com/Cacti/plugin_alarmmanager/pull/35) | Ordered suppressors and a single alarm-state writer, the extension points for escalation and `escalation_policy` suppression (section 5 A5) |
| Cacti/plugin_credentials [#4](https://github.com/Cacti/plugin_credentials/pull/4), [#7](https://github.com/Cacti/plugin_credentials/pull/7) | External secret providers (Vault, AWS, Azure, GCP, CyberArk, OpenBao) behind `credentials_get()` (section 7) |