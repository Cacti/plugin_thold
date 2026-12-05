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

Call it from:
- `thold_mail_notification()` in `includes/evaluate.php` (threshold alert, warning, restoral, re-alert);
- the device down and recovering branches in `includes/polling.php` (currently the
  `thold_mail(..., 'thold_dhost_mail')` and `thold_mail(..., 'thold_uhost_mail')` calls).

This is also the fix for the #718 report that device-down alerts never reached Telegram: the workaround only
patched the threshold path.

Normalized event, built from existing helpers (`get_email_subject()`, `get_thold_alert_text()`,
`thold_replace_threshold_tags()`), so every existing replacement tag keeps working:

```php
$event = [
    'class'          => 'alert',          // alert | warning | restoral | device_down | device_up
    'realert'        => false,            // thold_breach_count_step()['ra']
    'thold'          => $thold_data,      // or [] for device events
    'host'           => $h,
    'subject'        => $subject,
    'html'           => $message,
    'text'           => strip_tags(...),
    'lists'          => [$thold_data['notify_alert']],   // plus notify_warning when configured
    'recipients'     => ['to' => $to, 'bcc' => $bcc],    // get_thold_emails() result, legacy extras included
    'format_file'    => $format_file,
    'graphs'         => [['local_graph_id' => ..., 'timespan_days' => $thold_data['graph_timespan']]],
    'suppressed'     => $maint_dev,
];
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
        'rule_name'      => $thold['name_cache'],
        'rule_type'      => 'thold',
        'metric_value'   => $thold['lastread'],
        'suppressed'     => $event['suppressed'],
    ]
);

if (!AlarmManagerProducerBridge::owns($decision, 'email')) {
    thold_mail(...);                // unchanged legacy path
}

if (!AlarmManagerProducerBridge::owns($decision, 'script')) {
    thold_command_execution(...);   // unchanged legacy path
}
```

- `$identity` is `"{thold_id}:{class}:{lastchanged epoch}:{fail count}"` so a retried poller run produces
  the same receipt and cannot double-notify.
- Which channels Alarm Manager owns is decided by Alarm Manager's producer configuration
  (`plugin_alarmmanager_producer_config`, default, per template or per threshold). Thold has no setting
  for it, and the bridge falls back to `legacy` when Alarm Manager is disabled, missing, or fails.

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
  - `graphs`: `[{local_graph_id, timespan_days, url}]`, where `url` is the existing `<URL>` link.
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
      'source' => 'thold', 'resource_id' => (int) $id, 'stream_suffix' => '', 'acknowledged' => true|false,
  ]);
  ```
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
| `graphs` | `[{local_graph_id:int, timespan_days:int, url:string}]`, at most 4 | images (A6) |

Bump the envelope to `contract_version: 2`; version 1 events stay valid. Store the extra keys with the event
so retries use exactly what was submitted.

### A2. Email parity

Extend the `email` transport:
- **Recipients from event**: when the destination has "Use list recipients" set, take `to`/`bcc` from
  `context.recipients` or the list target, otherwise the destination `to`.
- BCC, format file wrapping (`reports_load_format_file()`, the same code thold uses), text-only option.
- Inline graph images when the body contains `<GRAPH>` (rendered as in A6).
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
event's class produces a delivery, exactly as if a rule had matched. These appear in the Events page as
decision reason `list:<id>`. Explicit rules still run; the delivery `UNIQUE (event_row_id, endpoint_id)` key
already prevents the same destination being sent twice. A rule can also match on notification list id
(`match.notification_lists`).

Each (delivery, target) keeps its own record and retry, generalizing the existing Twilio per-recipient model
to every provider.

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

Render at delivery time on the collector that delivers, so events stay small and a retry renders again:

```php
$png = rrdtool_function_graph($graph['local_graph_id'], 0, [
    'graph_start' => time() - $graph['timespan_days'] * 86400, 'graph_end' => time(),
    'image_format' => 'png', 'graph_theme' => 'modern', 'output_flag' => RRDTOOL_OUTPUT_STDOUT, 'disable_cache' => true,
], '');
```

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

`alarmmanager_acknowledge_source(array $data)` derives the stream key the same way the producer bridge does
(`sha256(source|poller|resource|stream_suffix|'centralized')`) and calls the existing
`alarmmanager_acknowledge()`. When an acknowledgment is made in Alarm Manager's own UI for a `thold` stream,
fire `api_plugin_hook_function('thold_alarm_acknowledged', ['resource_id' => …, 'acknowledged' => …])`.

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
| Alarm Manager fails during `publish()` | Bridge returns `legacy`; thold sends. |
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
- Unit: `thold_notify_dispatch()` with the bridge stubbed for `legacy`, owned `email`, owned `script` and
  thrown errors; identity stability across a repeated poller run.
- Behaviour tier: device down and up do not send twice when Alarm Manager owns devices; email-only output is
  byte-for-byte identical with Alarm Manager absent.
- Hook handlers: context for each list combination (alert only, warning, device global, device list, both,
  disabled list).

Alarm Manager:
- Contract v2 validation, size limits and v1 compatibility.
- List routing deduplicated against rules; per-target delivery records and retries.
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
