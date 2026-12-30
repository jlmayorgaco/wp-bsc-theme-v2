# Estructura observada en MySQL local

[Volver](../README.md) | [Consultas de lectura](estructura.sql)

121 tablas y 1003 columnas del prefijo wp_. El signo ? indica que admite NULL. U indica índice único y K índice ordinario. Los números entre paréntesis en índices indican longitud de prefijo. No incluye filas, valores por defecto ni permisos. El orden es el de MySQL. No usar como DDL.

## wp_actionscheduler_actions

```text
action_id bigint unsigned auto_increment
hook varchar(191)
status varchar(20)
scheduled_date_gmt datetime?
scheduled_date_local datetime?
priority tinyint unsigned
args varchar(191)?
schedule longtext?
group_id bigint unsigned
attempts int
last_attempt_gmt datetime?
last_attempt_local datetime?
claim_id bigint unsigned
extended_args varchar(8000)?

K args (args)
K claim_id_status_priority_scheduled_date_gmt (claim_id, status, priority, scheduled_date_gmt)
K claim_id_status_scheduled_date_gmt (claim_id, status, scheduled_date_gmt)
K group_id (group_id)
K hook_status_scheduled_date_gmt (hook(163), status, scheduled_date_gmt)
K last_attempt_gmt (last_attempt_gmt)
PK (action_id)
K scheduled_date_gmt (scheduled_date_gmt)
K status_claim_id (status, claim_id)
K status_last_attempt_gmt (status, last_attempt_gmt)
K status_scheduled_date_gmt (status, scheduled_date_gmt)
```

## wp_actionscheduler_claims

```text
claim_id bigint unsigned auto_increment
date_created_gmt datetime?

K date_created_gmt (date_created_gmt)
PK (claim_id)
```

## wp_actionscheduler_groups

```text
group_id bigint unsigned auto_increment
slug varchar(255)

PK (group_id)
K slug (slug(191))
```

## wp_actionscheduler_logs

```text
log_id bigint unsigned auto_increment
action_id bigint unsigned
message text
log_date_gmt datetime?
log_date_local datetime?

K action_id (action_id)
K log_date_gmt (log_date_gmt)
PK (log_id)
```

## wp_bsc_bi_ad_day

```text
account_id varchar(48)
ad_id varchar(48)
local_day date
timezone_name varchar(64)
currency char(3)
adset_id varchar(48)
campaign_id varchar(48)
impressions bigint unsigned
clicks bigint unsigned
spend_minor bigint unsigned
synced_at datetime(6)

K by_campaign (account_id, campaign_id, local_day)
K daily_spend (currency, local_day)
PK (account_id, ad_id, local_day)
```

## wp_bsc_bi_episodes

```text
id char(36)
thread_id char(36)
subject_key binary(32)?
channel varchar(12)
purpose varchar(20)
started_at datetime(6)
first_useful_at datetime(6)?
first_bot_at datetime(6)?
first_handoff_at datetime(6)?
first_agent_at datetime(6)?
resolved_at datetime(6)?
outcome varchar(32)?
playbook_version varchar(32)?
expires_at datetime(6)

K cohort (purpose, channel, started_at)
U one_start (thread_id, started_at)
K person (subject_key, started_at)
PK (id)
K purge (expires_at)
```

## wp_bsc_bi_inputs

```text
id bigint unsigned auto_increment
kind varchar(16)
ref varchar(100)
valid_from date
payload longtext
actor bigint unsigned
created_utc datetime

K lookup_date (kind, ref, valid_from)
PK (id)
```

## wp_bsc_bi_movements

```text
id bigint unsigned auto_increment
evidence_key binary(32)
order_id bigint unsigned
kind varchar(16)
amount_minor bigint
currency char(3)
effective_at datetime(6)
received_at datetime(6)

K accounting_period (currency, effective_at, kind)
U movement_once (evidence_key)
K order_timeline (order_id, effective_at)
PK (id)
```

## wp_bsc_bi_order_credit

```text
order_id bigint unsigned
model_version varchar(24)
episode_id char(36)?
touch_id bigint unsigned?
evidence varchar(32)
assigned_at datetime(6)
expires_at datetime(6)

K conversion (episode_id, model_version)
PK (order_id, model_version)
K purge (expires_at)
K source_touch (touch_id, model_version)
```

## wp_bsc_bi_signals

```text
id bigint unsigned auto_increment
event_key binary(32)
episode_id char(36)?
channel varchar(12)
object_key binary(32)?
parent_key binary(32)?
media_key binary(32)?
order_id bigint unsigned?
kind varchar(40)
actor varchar(16)
topic varchar(32)?
label_source varchar(16)?
product_id bigint unsigned?
variation_id bigint unsigned?
order_item_id bigint unsigned?
units_delta int?
item_net_minor bigint?
currency char(3)?
occurred_at datetime(6)
received_at datetime(6)
expires_at datetime(6)

K comment_thread (parent_key, occurred_at)
K episode_steps (episode_id, occurred_at)
K interaction (object_key, occurred_at)
U once_per_fact (event_key)
K order_detail (order_id, order_item_id)
K period (kind, occurred_at, channel)
PK (id)
K product_period (product_id, variation_id, occurred_at)
K purge (expires_at)
```

## wp_bsc_bi_stock

```text
observed date
recorded_utc datetime
payload longtext

PK (observed)
```

## wp_bsc_bi_touches

```text
id bigint unsigned auto_increment
touch_key binary(32)
episode_id char(36)?
session_key binary(32)?
evidence varchar(32)
account_id varchar(48)?
ad_id varchar(48)?
campaign_code varchar(80)?
receipt_ref binary(32)?
occurred_at datetime(6)
expires_at datetime(6)

K ad_time (account_id, ad_id, occurred_at)
K contact_time (episode_id, occurred_at)
U one_touch (touch_key)
PK (id)
K purge (expires_at)
K session_time (session_key, occurred_at)
```

## wp_bsc_chat_address_requests

```text
id bigint unsigned auto_increment
order_fp binary(32)
order_id bigint unsigned
thread_id char(36)
customer_id bigint unsigned
address_fp binary(32)
cipher mediumblob
created_at bigint unsigned
expires_at bigint unsigned

K by_expiry (expires_at)
K by_thread (thread_id)
U one_per_order (order_fp)
PK (id)
```

## wp_bsc_chat_automation_settings

```text
team_id bigint unsigned
account_id bigint unsigned
channel varchar(12)
version bigint unsigned
items_json mediumtext
updated_by bigint unsigned
updated_at bigint unsigned

PK (team_id, account_id, channel)
```

## wp_bsc_chat_autonomy_changes

```text
id bigint unsigned auto_increment
intent varchar(32)
channel varchar(12)
from_level varchar(12)
to_level varchar(12)
reason varchar(24)
actor_id bigint unsigned
changed_at datetime(6)

K by_scope (intent, channel, changed_at)
PK (id)
```

## wp_bsc_chat_autonomy_examples

```text
id bigint unsigned auto_increment
suggestion_id char(64)
intent varchar(32)
channel varchar(12)
outcome varchar(12)
body varchar(300)
created_at datetime(6)

K by_scope (intent, channel, id)
U once_per_suggestion (suggestion_id)
PK (id)
```

## wp_bsc_chat_autonomy_levels

```text
intent varchar(32)
channel varchar(12)
level varchar(12)
changed_by bigint unsigned
changed_at datetime(6)

PK (intent, channel)
```

## wp_bsc_chat_autonomy_outcomes

```text
id bigint unsigned auto_increment
suggestion_id char(64)
intent varchar(32)
channel varchar(12)
outcome varchar(12)
created_at datetime(6)
decided_at datetime(6)?

K by_scope (intent, channel, outcome, decided_at)
U once_per_suggestion (suggestion_id)
PK (id)
```

## wp_bsc_chat_campaign_members

```text
id char(36)
campaign_id char(36)
identity_id char(36)
thread_id char(36)
customer_id bigint unsigned
state varchar(12)
reason varchar(48)?
job_id char(36)?
updated_at bigint unsigned

K by_identity (identity_id)
K by_state (campaign_id, state)
U one_per_person (campaign_id, identity_id)
PK (id)
```

## wp_bsc_chat_campaigns

```text
id char(36)
team_id bigint unsigned
account_id bigint unsigned
channel varchar(12)
name varchar(80)
state varchar(16)
version bigint unsigned
segment_json varchar(512)
body mediumtext
send_at bigint unsigned
built_at bigint unsigned?
audience_size bigint unsigned
created_by bigint unsigned
created_at bigint unsigned
updated_at bigint unsigned

K by_created (team_id, created_at)
K by_team_state (team_id, state, send_at)
PK (id)
```

## wp_bsc_chat_carts

```text
id char(36)
thread_id char(36)
active_thread_id char(36)?
version bigint unsigned
state varchar(16)
currency char(3)
subtotal_cents bigint unsigned
quote_digest binary(32)
session_key binary(32)?
expires_at datetime(6)
updated_at datetime(6)

K cart_history (thread_id, updated_at)
K expire (state, expires_at)
PK (id)
U single_active (active_thread_id)
```

## wp_bsc_chat_changes

```text
change_id bigint unsigned auto_increment
team_id bigint unsigned
thread_id char(36)?
entity varchar(32)
ref_id char(36)?
version bigint unsigned
actor_id bigint unsigned?
reason varchar(64)?
recorded_at datetime(6)

K audit_thread (thread_id, change_id)
K delta (team_id, change_id)
PK (change_id)
K retention (recorded_at)
```

## wp_bsc_chat_cod_confirmations

```text
order_id bigint unsigned
state varchar(12)
reason varchar(20)
thread_id char(36)
origin varchar(16)
actor_id bigint unsigned
asked_at bigint unsigned
updated_at bigint unsigned

K by_state (state, asked_at)
K by_thread (thread_id, state)
PK (order_id)
```

## wp_bsc_chat_cod_holds

```text
order_id bigint unsigned
cart_id char(36)?
state varchar(10)
until_at bigint unsigned
updated_at bigint unsigned

K by_cart (cart_id, state)
PK (order_id)
```

## wp_bsc_chat_configs

```text
scope_key varchar(96)
version bigint unsigned
state varchar(12)
active_scope varchar(96)?
config_json mediumtext
actor_id bigint unsigned
created_at datetime(6)

U active_version (active_scope)
PK (scope_key, version)
```

## wp_bsc_chat_consents

```text
id char(36)
identity_id char(36)
purpose varchar(32)
version bigint unsigned
decision varchar(12)
source varchar(32)
policy_version varchar(48)
evidence_cipher blob?
created_at datetime(6)

U consent_log (identity_id, purpose, version)
PK (id)
```

## wp_bsc_chat_corpus_cases

```text
id varchar(19)
team_id bigint unsigned
category varchar(16)
channel varchar(12)
expect_route varchar(12)
critical tinyint
body mediumtext
created_by bigint unsigned
created_at bigint unsigned

K by_team (team_id, created_at)
PK (id)
```

## wp_bsc_chat_events

```text
id char(36)
dedupe_key binary(32)
kind varchar(48)
thread_id char(36)?
payload_cipher mediumblob?
actor_id bigint unsigned?
body_digest binary(32)?
result_ref char(36)?
state varchar(20)
received_at datetime(6)
occurred_at datetime(6)?
expires_at datetime(6)?

U event_once (dedupe_key)
K pending (state, received_at)
PK (id)
K retention (expires_at)
```

## wp_bsc_chat_identities

```text
id char(36)
channel varchar(12)
account_key binary(32)
subject_key binary(32)
profile_cipher blob
customer_id bigint unsigned?
verified_at datetime(6)?
created_at datetime(6)

K customer_lookup (customer_id)
PK (id)
U provider_identity (channel, account_key, subject_key)
```

## wp_bsc_chat_jobs

```text
id char(36)
dedupe_key binary(32)
thread_id char(36)?
kind varchar(32)
purpose varchar(32)?
ref_id char(36)
generation bigint unsigned?
version bigint unsigned
state varchar(16)
due_at datetime(6)
lease_until datetime(6)?
lease_id char(36)?
attempts smallint unsigned
last_reason varchar(64)?
created_at datetime(6)

K by_ref (ref_id)
K cancel_thread (thread_id, purpose, state)
K expired_lease (state, lease_until)
U job_once (dedupe_key)
PK (id)
K take_due (state, due_at, id)
```

## wp_bsc_chat_knowledge_entries

```text
id bigint unsigned auto_increment
team_id bigint unsigned
topic varchar(24)
title varchar(160)
body mediumtext
source varchar(240)
status varchar(12)
valid_from bigint unsigned
valid_until bigint unsigned
version bigint unsigned
created_by bigint unsigned
updated_by bigint unsigned
created_at bigint unsigned
updated_at bigint unsigned

K by_team (team_id, status, topic, id)
PK (id)
```

## wp_bsc_chat_knowledge_gaps

```text
id bigint unsigned auto_increment
team_id bigint unsigned
gap_key char(64)
sample varchar(240)
topic varchar(24)
hits bigint unsigned
state varchar(12)
entry_id bigint unsigned
first_seen bigint unsigned
last_seen bigint unsigned
updated_by bigint unsigned
updated_at bigint unsigned

U by_key (team_id, gap_key)
K by_state (team_id, state, hits)
PK (id)
```

## wp_bsc_chat_knowledge_teams

```text
team_id bigint unsigned
entries bigint unsigned

PK (team_id)
```

## wp_bsc_chat_lines

```text
cart_id char(36)
position_no smallint unsigned
product_id bigint unsigned
variation_id bigint unsigned?
variant_key varchar(160)?
quantity smallint unsigned
unit_cents bigint unsigned
total_cents bigint unsigned

K catalog (product_id, variation_id)
PK (cart_id, position_no)
```

## wp_bsc_chat_link_attempts

```text
id bigint unsigned auto_increment
sender_fp binary(32)
at bigint unsigned

K by_sender (sender_fp, at)
K by_time (at)
PK (id)
```

## wp_bsc_chat_links

```text
id char(36)
thread_id char(36)
cart_id char(36)?
cart_version bigint unsigned?
purpose varchar(24)
token_digest binary(32)
secret_cipher blob?
session_key binary(32)?
state varchar(16)
expires_at datetime(6)
used_at datetime(6)?

K expire (state, expires_at)
K invalidate_cart (cart_id, state)
PK (id)
U single_token (token_digest)
```

## wp_bsc_chat_messages

```text
id char(36)
thread_id char(36)
sequence_no bigint unsigned
event_id char(36)?
provider_key binary(32)?
author varchar(16)
actor_id bigint unsigned?
kind varchar(16)
body_cipher mediumblob
delivery varchar(20)
sent_at datetime(6)?
created_at datetime(6)

U cause_once (event_id, kind, author)
PK (id)
U provider_message (provider_key)
K retention (created_at)
U timeline (thread_id, sequence_no)
```

## wp_bsc_chat_notify_claims

```text
claim_key varchar(80)
expires_at bigint unsigned

K by_expiry (expires_at)
PK (claim_key)
```

## wp_bsc_chat_notify_prefs

```text
user_id bigint unsigned
enabled tinyint unsigned
push tinyint unsigned
mail tinyint unsigned
updated_at bigint unsigned

PK (user_id)
```

## wp_bsc_chat_notify_subs

```text
user_id bigint unsigned
endpoint_hash binary(32)
endpoint varchar(1000)
client_key varchar(200)
auth_key varchar(100)
created_at bigint unsigned
secret mediumtext?

PK (user_id, endpoint_hash)
```

## wp_bsc_chat_orders

```text
id char(36)
thread_id char(36)
cart_id char(36)
cart_version bigint unsigned
order_id bigint unsigned
verified_payment_key binary(32)?
requires_review tinyint unsigned
updated_at datetime(6)

U one_checkout (cart_id, cart_version)
U one_order (order_id)
PK (id)
K thread_orders (thread_id, updated_at)
```

## wp_bsc_chat_pickups

```text
id char(36)
customer_id bigint unsigned
product_id bigint unsigned
variant_key varchar(64)
quantity smallint unsigned
state varchar(10)
active tinyint unsigned?
attempts tinyint unsigned
created_at bigint unsigned
expires_at bigint unsigned
closed_at bigint unsigned?

K by_customer (customer_id, state, expires_at)
K due_pickups (active, attempts, expires_at)
U one_active_pickup (customer_id, product_id, variant_key, active)
PK (id)
```

## wp_bsc_chat_playbook_drafts

```text
team_id bigint unsigned
intent varchar(32)
content mediumtext
version bigint unsigned
updated_by bigint unsigned
updated_at bigint unsigned

PK (team_id, intent)
```

## wp_bsc_chat_playbook_versions

```text
id bigint unsigned auto_increment
team_id bigint unsigned
intent varchar(32)
number bigint unsigned
content mediumtext
published_by bigint unsigned
published_at bigint unsigned
retired_by bigint unsigned
retired_at bigint unsigned

U by_number (team_id, intent, number)
K live (team_id, intent, retired_at)
PK (id)
```

## wp_bsc_chat_prefs

```text
identity_id char(36)
customer_id bigint unsigned
profile_cipher mediumblob
revision bigint unsigned

K customer (customer_id, identity_id)
PK (identity_id)
```

## wp_bsc_chat_quick_replies

```text
id char(36)
team_id bigint unsigned
shortcut varchar(32)
body varchar(1000)
version bigint unsigned
updated_by bigint unsigned
updated_at bigint unsigned

U one_shortcut_per_team (team_id, shortcut)
PK (id)
```

## wp_bsc_chat_reads

```text
thread_id char(36)
agent_id bigint unsigned
last_sequence bigint unsigned

K by_agent (agent_id, thread_id)
PK (thread_id, agent_id)
```

## wp_bsc_chat_redeem

```text
link_id char(36)
redeem_session binary(32)
claim_nonce binary(16)
claimed_at datetime(6)

K by_claimed (claimed_at)
PK (link_id)
```

## wp_bsc_chat_restock

```text
account_id bigint unsigned
team_id bigint unsigned
channel varchar(16)
id char(36)
identity_id char(36)
product_id bigint unsigned
payload mediumblob

K identity_lookup (identity_id)
PK (account_id, team_id, channel, id)
K product_lookup (product_id)
```

## wp_bsc_chat_saved_filters

```text
id char(36)
team_id bigint unsigned
user_id bigint unsigned
name_key varchar(40)
name varchar(40)
filter_json varchar(600)
created_at bigint unsigned

U one_name_per_user (team_id, user_id, name_key)
PK (id)
```

## wp_bsc_chat_script_books

```text
team_id bigint unsigned
version bigint unsigned
book mediumtext
updated_by bigint unsigned
updated_at bigint unsigned

PK (team_id)
```

## wp_bsc_chat_shadow_runs

```text
thread_id varchar(36)
advisor_ref varchar(64)
period varchar(10)
state varchar(10)
intent varchar(32)
level varchar(10)
status varchar(10)
reason varchar(32)
violations varchar(120)
tools varchar(64)
assistant_act varchar(10)
advisor_act varchar(10)
act_match tinyint unsigned
derived_match tinyint unsigned
assistant_derived tinyint unsigned
advisor_derived tinyint unsigned
price_match varchar(14)
product_match varchar(14)
assistant_len smallint unsigned
advisor_len smallint unsigned
cost_micro bigint unsigned
created_at bigint unsigned

K by_created (created_at)
K by_period (period)
PK (thread_id, advisor_ref)
```

## wp_bsc_chat_skin_profile

```text
customer_id bigint unsigned
state varchar(10)
policy_version varchar(48)
profile_cipher varchar(1024)
revision bigint unsigned
granted_at bigint unsigned
updated_at bigint unsigned

PK (customer_id)
```

## wp_bsc_chat_snoozes

```text
thread_id char(36)
team_id bigint unsigned
until_at bigint unsigned
actor_id bigint unsigned
created_at bigint unsigned
woken_at bigint unsigned?
wake_reason varchar(8)?

K hidden_by_team (team_id, woken_at, until_at)
PK (thread_id)
```

## wp_bsc_chat_special_orders

```text
id bigint unsigned auto_increment
thread_id char(36)
order_fp binary(32)
customer_id bigint unsigned?
phone_fp binary(32)?
cipher mediumblob
product_ref bigint unsigned?
quantity tinyint unsigned
deposit_cents bigint unsigned?
consent_version varchar(48)
created_at bigint unsigned
expires_at bigint unsigned

K by_customer (customer_id)
K by_expiry (expires_at)
K by_phone (phone_fp)
K by_thread (thread_id)
U one_per_order (order_fp)
PK (id)
```

## wp_bsc_chat_team_alerts

```text
thread_id char(36)
waiting_since bigint unsigned
team_id bigint unsigned
alerted_at bigint unsigned

K by_team (team_id, alerted_at)
PK (thread_id, waiting_since)
```

## wp_bsc_chat_team_settings

```text
team_id bigint unsigned
auto_assign tinyint unsigned
max_wait bigint unsigned
updated_by bigint unsigned
updated_at bigint unsigned

PK (team_id)
```

## wp_bsc_chat_team_shifts

```text
team_id bigint unsigned
user_id bigint unsigned
timezone varchar(48)
available tinyint unsigned
windows varchar(600)
updated_by bigint unsigned
updated_at bigint unsigned

PK (team_id, user_id)
```

## wp_bsc_chat_thread_links

```text
id char(32)
thread_a char(36)
channel_a varchar(12)
thread_b char(36)
channel_b varchar(12)
proof varchar(12)
customer_id bigint unsigned?
linked_at bigint unsigned
revoked_at bigint unsigned?
revoked_by bigint unsigned?

K by_b (thread_b)
K by_customer (customer_id)
U one_per_pair (thread_a, thread_b)
PK (id)
```

## wp_bsc_chat_thread_tags

```text
thread_id char(36)
tag varchar(24)
label varchar(24)
team_id bigint unsigned
created_at bigint unsigned

K by_team_tag (team_id, tag, thread_id)
PK (thread_id, tag)
```

## wp_bsc_chat_threads

```text
id char(36)
identity_id char(36)
team_id bigint unsigned
state varchar(12)
owner_id bigint unsigned?
version bigint unsigned
generation bigint unsigned
sequence_no bigint unsigned
reason varchar(64)?
waiting_since datetime(6)?
last_inbound_at datetime(6)?
last_activity_at datetime(6)
resolved_at datetime(6)?

U one_inbox_thread (identity_id)
K owner_recent (owner_id, state, last_activity_at, id)
PK (id)
K team_queue (team_id, state, waiting_since, id)
K team_recent (team_id, last_activity_at, id)
```

## wp_bsc_chat_web_contacts

```text
id bigint unsigned auto_increment
sid char(32)
thread_id char(36)
phone_fp binary(32)
contact_cipher mediumblob
preference varchar(12)
purpose varchar(24)
verified tinyint unsigned
consent_version varchar(48)
consent_hash char(64)
created_at bigint unsigned
expires_at bigint unsigned

K by_expiry (expires_at)
K by_thread (thread_id)
U one_per_phone (phone_fp)
U one_per_session (sid)
PK (id)
```

## wp_bsc_chat_web_handoff

```text
code_fp binary(32)
sid char(32)
expires_at bigint unsigned
used_at bigint unsigned?
summary_cipher mediumblob?
key_fp binary(32)?
replay_cipher mediumblob?

K by_expiry (expires_at)
K by_session (sid)
PK (code_fp)
```

## wp_bsc_chat_web_outbox

```text
sid char(32)
seq bigint unsigned
body_cipher mediumblob
created_at bigint unsigned

PK (sid, seq)
```

## wp_bsc_chat_web_rate

```text
bucket binary(32)
window_start bigint unsigned
hits bigint unsigned

K by_window (window_start)
PK (bucket)
```

## wp_bsc_chat_web_sessions

```text
sid char(32)
gen bigint unsigned
prev_until bigint unsigned
rotated_at bigint unsigned
created_at bigint unsigned
expires_at bigint unsigned
revoked tinyint unsigned
out_seq bigint unsigned

K by_expiry (expires_at)
PK (sid)
```

## wp_bsc_chat_workshop_attendance

```text
order_id bigint unsigned
workshop_id bigint unsigned
slot_key varchar(36)
present smallint unsigned
staff_id bigint unsigned
marked_at bigint unsigned
erased_at bigint unsigned?

K by_session (workshop_id, slot_key)
PK (order_id, workshop_id, slot_key)
```

## wp_bsc_chat_workshop_kit_delivery

```text
order_id bigint unsigned
workshop_id bigint unsigned
slot_key varchar(36)
state varchar(10)
present smallint unsigned
times smallint unsigned
kit_print char(64)
items mediumtext
delivered_by bigint unsigned
delivered_at bigint unsigned
reverted_by bigint unsigned?
reverted_at bigint unsigned?
erased_at bigint unsigned?

K by_session (workshop_id, slot_key)
PK (order_id, workshop_id, slot_key)
```

## wp_bsc_customer_followups

```text
contact_key varchar(191)
user_id bigint unsigned
latest_order_id bigint unsigned
last_purchase_at datetime
repurchase_due_at datetime
repurchase_retry_at datetime
repurchase_sent_at datetime?
inactivity_due_at datetime
inactivity_retry_at datetime
inactivity_sent_at datetime?
updated_at datetime

K inactivity_retry_at (inactivity_retry_at)
K latest_order_id (latest_order_id)
PK (contact_key)
K repurchase_retry_at (repurchase_retry_at)
K user_id (user_id)
```

## wp_bsc_points_ledger

```text
id bigint unsigned auto_increment
user_id bigint unsigned
delta int
balance_after int
reason varchar(64)
order_id bigint unsigned?
meta longtext?
created_at datetime DEFAULT_GENERATED
event_key varchar(191)?

U event_key (event_key)
K order_idx (order_id)
PK (id)
K user_created (user_id, created_at)
```

## wp_bsc_sale_backups

```text
id bigint unsigned auto_increment
order_id bigint unsigned
order_uuid varchar(36)
fingerprint varchar(64)
payload longtext
state varchar(20)
attempts int unsigned
created_at datetime
attempted_at datetime?
error varchar(255)

K delivery (state, attempted_at)
PK (id)
U snapshot (order_uuid, fingerprint)
```

## wp_bsc_skin_quiz_events

```text
id bigint unsigned auto_increment
created_at datetime
date date
run_id bigint unsigned
event varchar(80)
mode varchar(16)
user_id bigint unsigned
variant varchar(80)
meta_json longtext?

K date (date)
K event (event)
PK (id)
K run_id (run_id)
K user_id (user_id)
```

## wp_bsc_skin_quiz_runs

```text
id bigint unsigned auto_increment
created_at datetime
expires_at datetime
user_id bigint unsigned
email varchar(190)
mode varchar(16)
status varchar(32)
fallback tinyint(1)
skin_type varchar(60)
needs_json longtext?
product_ids text?
bundle_title varchar(255)
total_raw decimal(18,2)
currency varchar(12)
usage_json longtext?
answers_json longtext?
ai_json longtext?
image_path text?
image_mime varchar(80)
image_size bigint unsigned
original_name varchar(255)
share_token varchar(80)
variant varchar(80)

K created_at (created_at)
K expires_at (expires_at)
PK (id)
K share_token (share_token)
K user_id (user_id)
```

## wp_bsc_workshop_bookings

```text
id bigint unsigned auto_increment
workshop_id bigint unsigned
slot_key varchar(36)
email_hash char(64)
name varchar(120)
email varchar(254)
seats smallint unsigned
amount int unsigned
status varchar(12)
created_at bigint unsigned
receipt_sent bigint unsigned
confirmation_sent bigint unsigned
reminder_for bigint unsigned
reminder_sent bigint unsigned
notice_sent bigint unsigned
mail_due bigint unsigned
force_reminder tinyint unsigned
order_id bigint unsigned
hold_until bigint unsigned

K email_hash (email_hash)
K mail_due (mail_due)
K order_id (order_id)
PK (id)
U workshop_guest (workshop_id, slot_key, email_hash)
K workshop_slots (workshop_id, slot_key, status)
```

## wp_commentmeta

```text
meta_id bigint unsigned auto_increment
comment_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K comment_id (comment_id)
K meta_key (meta_key(191))
PK (meta_id)
```

## wp_comments

```text
comment_ID bigint unsigned auto_increment
comment_post_ID bigint unsigned
comment_author tinytext
comment_author_email varchar(100)
comment_author_url varchar(200)
comment_author_IP varchar(100)
comment_date datetime
comment_date_gmt datetime
comment_content text
comment_karma int
comment_approved varchar(20)
comment_agent varchar(255)
comment_type varchar(20)
comment_parent bigint unsigned
user_id bigint unsigned

K comment_approved_date_gmt (comment_approved, comment_date_gmt)
K comment_author_email (comment_author_email(10))
K comment_date_gmt (comment_date_gmt)
K comment_parent (comment_parent)
K comment_post_ID (comment_post_ID)
PK (comment_ID)
K woo_idx_comment_approved_type (comment_approved, comment_type, comment_post_ID)
K woo_idx_comment_date_type (comment_date_gmt, comment_type, comment_approved, comment_post_ID)
K woo_idx_comment_type (comment_type)
```

## wp_links

```text
link_id bigint unsigned auto_increment
link_url varchar(255)
link_name varchar(255)
link_image varchar(255)
link_target varchar(25)
link_description varchar(255)
link_visible varchar(20)
link_owner bigint unsigned
link_rating int
link_updated datetime
link_rel varchar(255)
link_notes mediumtext
link_rss varchar(255)

K link_visible (link_visible)
PK (link_id)
```

## wp_options

```text
option_id bigint unsigned auto_increment
option_name varchar(191)
option_value longtext
autoload varchar(20)

K autoload (autoload)
U option_name (option_name)
PK (option_id)
```

## wp_postmeta

```text
meta_id bigint unsigned auto_increment
post_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K meta_key (meta_key(191))
K post_id (post_id)
PK (meta_id)
```

## wp_posts

```text
ID bigint unsigned auto_increment
post_author bigint unsigned
post_date datetime
post_date_gmt datetime
post_content longtext
post_title text
post_excerpt text
post_status varchar(20)
comment_status varchar(20)
ping_status varchar(20)
post_password varchar(255)
post_name varchar(200)
to_ping text
pinged text
post_modified datetime
post_modified_gmt datetime
post_content_filtered longtext
post_parent bigint unsigned
guid varchar(255)
menu_order int
post_type varchar(20)
post_mime_type varchar(100)
comment_count bigint

K post_author (post_author)
K post_name (post_name(191))
K post_parent (post_parent)
PK (ID)
K type_status_author (post_type, post_status, post_author)
K type_status_date (post_type, post_status, post_date, ID)
```

## wp_term_relationships

```text
object_id bigint unsigned
term_taxonomy_id bigint unsigned
term_order int

PK (object_id, term_taxonomy_id)
K term_taxonomy_id (term_taxonomy_id)
```

## wp_term_taxonomy

```text
term_taxonomy_id bigint unsigned auto_increment
term_id bigint unsigned
taxonomy varchar(32)
description longtext
parent bigint unsigned
count bigint

PK (term_taxonomy_id)
K taxonomy (taxonomy)
U term_id_taxonomy (term_id, taxonomy)
```

## wp_termmeta

```text
meta_id bigint unsigned auto_increment
term_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K meta_key (meta_key(191))
PK (meta_id)
K term_id (term_id)
```

## wp_terms

```text
term_id bigint unsigned auto_increment
name varchar(200)
slug varchar(200)
term_group bigint

K name (name(191))
PK (term_id)
K slug (slug(191))
```

## wp_usermeta

```text
umeta_id bigint unsigned auto_increment
user_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K meta_key (meta_key(191))
PK (umeta_id)
K user_id (user_id)
```

## wp_users

```text
ID bigint unsigned auto_increment
user_login varchar(60)
user_pass varchar(255)
user_nicename varchar(50)
user_email varchar(100)
user_url varchar(100)
user_registered datetime
user_activation_key varchar(255)
user_status int
display_name varchar(250)

PK (ID)
K user_email (user_email)
K user_login_key (user_login)
K user_nicename (user_nicename)
```

## wp_wc_admin_note_actions

```text
action_id bigint unsigned auto_increment
note_id bigint unsigned
name varchar(255)
label varchar(255)
query longtext
status varchar(255)
actioned_text varchar(255)
nonce_action varchar(255)?
nonce_name varchar(255)?

K note_id (note_id)
PK (action_id)
```

## wp_wc_admin_notes

```text
note_id bigint unsigned auto_increment
name varchar(255)
type varchar(20)
locale varchar(20)
title longtext
content longtext
content_data longtext?
status varchar(200)
source varchar(200)
date_created datetime
date_reminder datetime?
is_snoozable tinyint(1)
layout varchar(20)
image varchar(200)?
is_deleted tinyint(1)
is_read tinyint(1)
icon varchar(200)

PK (note_id)
```

## wp_wc_category_lookup

```text
category_tree_id bigint unsigned
category_id bigint unsigned

PK (category_tree_id, category_id)
```

## wp_wc_customer_lookup

```text
customer_id bigint unsigned auto_increment
user_id bigint unsigned?
username varchar(60)
first_name varchar(255)
last_name varchar(255)
email varchar(100)?
date_last_active timestamp?
date_registered timestamp?
country char(2)
postcode varchar(20)
city varchar(100)
state varchar(100)

K email (email)
PK (customer_id)
U user_id (user_id)
```

## wp_wc_download_log

```text
download_log_id bigint unsigned auto_increment
timestamp datetime
permission_id bigint unsigned
user_id bigint unsigned?
user_ip_address varchar(100)?

K permission_id (permission_id)
PK (download_log_id)
K timestamp (timestamp)
```

## wp_wc_email_unsubscribes

```text
id bigint unsigned auto_increment
email_hash char(64)
email_kind varchar(64)
action varchar(20)
created_at datetime

K email_hash_kind (email_hash, email_kind)
PK (id)
```

## wp_wc_order_addresses

```text
id bigint unsigned auto_increment
order_id bigint unsigned
address_type varchar(20)?
first_name text?
last_name text?
company text?
address_1 text?
address_2 text?
city text?
state text?
postcode text?
country text?
email varchar(320)?
phone varchar(100)?

U address_type_order_id (address_type, order_id)
K email (email(191))
K order_id (order_id)
K phone (phone)
PK (id)
```

## wp_wc_order_coupon_lookup

```text
order_id bigint unsigned
coupon_id bigint
date_created datetime
discount_amount double

K coupon_id (coupon_id)
K date_created (date_created)
PK (order_id, coupon_id)
```

## wp_wc_order_operational_data

```text
id bigint unsigned auto_increment
order_id bigint unsigned?
created_via varchar(100)?
woocommerce_version varchar(20)?
prices_include_tax tinyint(1)?
coupon_usages_are_counted tinyint(1)?
download_permission_granted tinyint(1)?
cart_hash varchar(100)?
new_order_email_sent tinyint(1)?
order_key varchar(100)?
order_stock_reduced tinyint(1)?
date_paid_gmt datetime?
date_completed_gmt datetime?
shipping_tax_amount decimal(26,8)?
shipping_total_amount decimal(26,8)?
discount_tax_amount decimal(26,8)?
discount_total_amount decimal(26,8)?
recorded_sales tinyint(1)?

U order_id (order_id)
K order_key (order_key)
PK (id)
```

## wp_wc_order_product_lookup

```text
order_item_id bigint unsigned
order_id bigint unsigned
product_id bigint unsigned
variation_id bigint unsigned
customer_id bigint unsigned?
date_created datetime
product_qty int
product_net_revenue double
product_gross_revenue double
coupon_amount double
tax_amount double
shipping_amount double
shipping_tax_amount double

K customer_id (customer_id)
K customer_product_date (customer_id, product_id, date_created)
K date_created (date_created)
K order_id (order_id)
PK (order_item_id, order_id)
K product_id (product_id)
```

## wp_wc_order_stats

```text
order_id bigint unsigned
parent_id bigint unsigned
date_created datetime
date_created_gmt datetime
date_paid datetime?
date_completed datetime?
num_items_sold int
total_sales double
tax_total double
shipping_total double
net_total double
returning_customer tinyint(1)?
status varchar(20)
customer_id bigint unsigned

K customer_id (customer_id)
K date_created (date_created)
K idx_date_paid_status_parent (date_paid, status, parent_id)
PK (order_id)
K status (status)
```

## wp_wc_order_tax_lookup

```text
order_id bigint unsigned
tax_rate_id bigint unsigned
date_created datetime
shipping_tax double
order_tax double
total_tax double

K date_created (date_created)
PK (order_id, tax_rate_id)
K tax_rate_id (tax_rate_id)
```

## wp_wc_orders

```text
id bigint unsigned
status varchar(20)?
currency varchar(10)?
type varchar(20)?
tax_amount decimal(26,8)?
total_amount decimal(26,8)?
customer_id bigint unsigned?
billing_email varchar(320)?
date_created_gmt datetime?
date_updated_gmt datetime?
parent_order_id bigint unsigned?
payment_method varchar(100)?
payment_method_title text?
transaction_id varchar(100)?
ip_address varchar(100)?
user_agent text?
customer_note text?

K billing_email (billing_email(191))
K customer_id_billing_email (customer_id, billing_email(171))
K customer_id_status (customer_id, status)
K date_created (date_created_gmt)
K date_updated (date_updated_gmt)
K parent_order_id (parent_order_id)
PK (id)
K status (status)
K transaction_id (transaction_id(20))
K type_status_date (type, status, date_created_gmt)
```

## wp_wc_orders_meta

```text
id bigint unsigned auto_increment
order_id bigint unsigned?
meta_key varchar(255)?
meta_value text?

K meta_key_value (meta_key(50), meta_value(20))
K order_id_meta_key_meta_value (order_id, meta_key(100), meta_value(82))
PK (id)
```

## wp_wc_product_attributes_lookup

```text
product_id bigint
product_or_parent_id bigint
taxonomy varchar(32)
term_id bigint
is_variation_attribute tinyint(1)
in_stock tinyint(1)

K is_variation_attribute_term_id (is_variation_attribute, term_id)
PK (product_or_parent_id, term_id, product_id, taxonomy)
K product_id (product_id)
K taxonomy_term_id_in_stock_product_or_parent_id (taxonomy, term_id, in_stock, product_or_parent_id)
```

## wp_wc_product_download_directories

```text
url_id bigint unsigned auto_increment
url varchar(256)
enabled tinyint(1)

PK (url_id)
K url (url(191))
```

## wp_wc_product_meta_lookup

```text
product_id bigint
sku varchar(100)?
global_unique_id varchar(100)?
virtual tinyint(1)?
downloadable tinyint(1)?
min_price decimal(19,4)?
max_price decimal(19,4)?
onsale tinyint(1)?
stock_quantity double?
stock_status varchar(100)?
rating_count bigint?
average_rating decimal(3,2)?
total_sales bigint?
tax_status varchar(100)?
tax_class varchar(100)?

K downloadable (downloadable)
K min_max_price (min_price, max_price)
K onsale (onsale)
PK (product_id)
K sku (sku(50))
K stock_quantity (stock_quantity)
K stock_status (stock_status)
K virtual (virtual)
```

## wp_wc_rate_limits

```text
rate_limit_id bigint unsigned auto_increment
rate_limit_key varchar(200)
rate_limit_expiry bigint unsigned
rate_limit_remaining smallint

PK (rate_limit_id)
U rate_limit_key (rate_limit_key(191))
```

## wp_wc_reserved_stock

```text
order_id bigint
product_id bigint
stock_quantity double
timestamp datetime
expires datetime

PK (order_id, product_id)
K product_id_expires (product_id, expires)
```

## wp_wc_tax_rate_classes

```text
tax_rate_class_id bigint unsigned auto_increment
name varchar(200)
slug varchar(200)

PK (tax_rate_class_id)
U slug (slug(191))
```

## wp_wc_webhooks

```text
webhook_id bigint unsigned auto_increment
status varchar(200)
name text
user_id bigint unsigned
delivery_url text
secret text
topic varchar(200)
date_created datetime
date_created_gmt datetime
date_modified datetime
date_modified_gmt datetime
api_version smallint
failure_count smallint
pending_delivery tinyint(1)

PK (webhook_id)
K user_id (user_id)
```

## wp_woocommerce_api_keys

```text
key_id bigint unsigned auto_increment
user_id bigint unsigned
description varchar(200)?
permissions varchar(10)
consumer_key char(64)
consumer_secret char(43)
nonces longtext?
truncated_key char(7)
last_access datetime?

K consumer_key (consumer_key)
K consumer_secret (consumer_secret)
PK (key_id)
```

## wp_woocommerce_attribute_taxonomies

```text
attribute_id bigint unsigned auto_increment
attribute_name varchar(200)
attribute_label varchar(200)?
attribute_type varchar(20)
attribute_orderby varchar(20)
attribute_public int

K attribute_name (attribute_name(20))
PK (attribute_id)
```

## wp_woocommerce_downloadable_product_permissions

```text
permission_id bigint unsigned auto_increment
download_id varchar(36)
product_id bigint unsigned
order_id bigint unsigned
order_key varchar(200)
user_email varchar(200)
user_id bigint unsigned?
downloads_remaining varchar(9)?
access_granted datetime
access_expires datetime?
download_count bigint unsigned

K download_order_key_product (product_id, order_id, order_key(16), download_id)
K download_order_product (download_id, order_id, product_id)
K idx_user_email (user_email(100))
K order_id (order_id)
PK (permission_id)
K user_order_remaining_expires (user_id, order_id, downloads_remaining, access_expires)
```

## wp_woocommerce_log

```text
log_id bigint unsigned auto_increment
timestamp datetime
level smallint
source varchar(200)
message longtext
context longtext?

K level (level)
PK (log_id)
```

## wp_woocommerce_order_itemmeta

```text
meta_id bigint unsigned auto_increment
order_item_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K meta_key (meta_key(32))
K order_item_id (order_item_id)
PK (meta_id)
```

## wp_woocommerce_order_items

```text
order_item_id bigint unsigned auto_increment
order_item_name text
order_item_type varchar(200)
order_id bigint unsigned

K order_id (order_id)
PK (order_item_id)
```

## wp_woocommerce_payment_tokenmeta

```text
meta_id bigint unsigned auto_increment
payment_token_id bigint unsigned
meta_key varchar(255)?
meta_value longtext?

K meta_key (meta_key(32))
K payment_token_id (payment_token_id)
PK (meta_id)
```

## wp_woocommerce_payment_tokens

```text
token_id bigint unsigned auto_increment
gateway_id varchar(200)
token text
user_id bigint unsigned
type varchar(200)
is_default tinyint(1)

PK (token_id)
K user_id (user_id)
```

## wp_woocommerce_sessions

```text
session_id bigint unsigned auto_increment
session_key char(32)
session_value longtext
session_expiry bigint unsigned

PK (session_id)
K session_expiry (session_expiry)
U session_key (session_key)
```

## wp_woocommerce_shipping_zone_locations

```text
location_id bigint unsigned auto_increment
zone_id bigint unsigned
location_code varchar(200)
location_type varchar(40)

K location_type_code (location_type(10), location_code(20))
PK (location_id)
K zone_id (zone_id)
```

## wp_woocommerce_shipping_zone_methods

```text
zone_id bigint unsigned
instance_id bigint unsigned auto_increment
method_id varchar(200)
method_order bigint unsigned
is_enabled tinyint(1)

K method_id (method_id(20))
PK (instance_id)
K zone_id (zone_id)
```

## wp_woocommerce_shipping_zones

```text
zone_id bigint unsigned auto_increment
zone_name varchar(200)
zone_order bigint unsigned

PK (zone_id)
K zone_order_id (zone_order, zone_id)
```

## wp_woocommerce_tax_rate_locations

```text
location_id bigint unsigned auto_increment
location_code varchar(200)
tax_rate_id bigint unsigned
location_type varchar(40)

K location_type_code (location_type(10), location_code(20))
PK (location_id)
K tax_rate_id (tax_rate_id)
```

## wp_woocommerce_tax_rates

```text
tax_rate_id bigint unsigned auto_increment
tax_rate_country varchar(2)
tax_rate_state varchar(200)
tax_rate varchar(8)
tax_rate_name varchar(200)
tax_rate_priority bigint unsigned
tax_rate_compound int
tax_rate_shipping int
tax_rate_order bigint unsigned
tax_rate_class varchar(200)

PK (tax_rate_id)
K tax_rate_class (tax_rate_class(10))
K tax_rate_country (tax_rate_country)
K tax_rate_priority (tax_rate_priority)
K tax_rate_state (tax_rate_state(2))
```
