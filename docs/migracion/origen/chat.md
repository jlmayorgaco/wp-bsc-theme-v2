# Rutas de conversaciones

[Índice](../README.md) · [Generador](../inventario.php)

35 operaciones base y 98 de descriptores aceptados por Routes::discover con resolvedor permitido. Prefijo actual /wp-json/bsc-chat/v1 y destino propuesto /api/v1/chat. Conservar método, sufijo y operación. Declaración no garantiza conexión en Module ni activación. Consultar los [contratos](../../chat-bsc/API.md) y la fuente para validaciones, parámetros base y permisos adicionales. ? indica campo explícitamente opcional. Los webhooks se registran aparte.

| Operación | Método y sufijo | Capacidad o guardia | Cuerpo o esquema | Consulta declarada | Éxito | Fuente |
|---|---|---|---|---|---|---|
| Assistant_get | `GET /settings` | bsc_chat_configure |  | cursor, limit | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Assistant_publish | `POST /settings/{version}/publish` | bsc_chat_configure | Version |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Assistant_save | `POST /settings/drafts` | bsc_chat_configure | ConfigDraft |  | 201 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Assistant_simulate | `POST /settings/{version}/simulate` | bsc_chat_configure | TestInput |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Attachments_coupon | `GET /attachments/coupon` | bsc_chat_reply |  | code string | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Attachments_product | `GET /attachments/product` | bsc_chat_reply |  | product_id int, variation_id int | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Audit_download | `POST /audit/privacy/exports/{export_id}/download` | bsc_chat_privacy | format enum |  | 200 | [audit.php](../../../plugins/bsc-chat/routes/audit.php) |
| Audit_erase | `POST /audit/privacy/erase` | bsc_chat_privacy | email string, confirmation string, version string |  | 200 | [audit.php](../../../plugins/bsc-chat/routes/audit.php) |
| Audit_export | `POST /audit/privacy/export` | bsc_chat_privacy | email string |  | 201 | [audit.php](../../../plugins/bsc-chat/routes/audit.php) |
| Audit_list | `GET /audit` | bsc_chat_configure |  | cursor, limit, actor int, entity string, action string, from string, to string | 200 | [audit.php](../../../plugins/bsc-chat/routes/audit.php) |
| Audit_review | `POST /audit/privacy/review` | bsc_chat_privacy | email string |  | 200 | [audit.php](../../../plugins/bsc-chat/routes/audit.php) |
| Automations_list | `GET /automations` | bsc_chat_followup |  |  | 200 | [automations.php](../../../plugins/bsc-chat/routes/automations.php) |
| Automations_update | `PUT /automations/{automation_key}` | bsc_chat_configure | version int, enabled? bool, delay_minutes? int, template_name? string |  | 200 | [automations.php](../../../plugins/bsc-chat/routes/automations.php) |
| Autonomy_change | `POST /autonomy/levels` | bsc_chat_configure | intent string, channel string, level enum, version int, confirmed bool |  | 200 | [autonomy.php](../../../plugins/bsc-chat/routes/autonomy.php) |
| Autonomy_examples | `GET /autonomy/examples` | bsc_chat_configure |  | intent string, via string | 200 | [autonomy.php](../../../plugins/bsc-chat/routes/autonomy.php) |
| Autonomy_matrix | `GET /autonomy` | bsc_chat_configure |  |  | 200 | [autonomy.php](../../../plugins/bsc-chat/routes/autonomy.php) |
| Campaigns_audience | `POST /campaigns/{campaign_id}/audience` | bsc_chat_followup | version int |  | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_cancel | `POST /campaigns/{campaign_id}/cancel` | bsc_chat_followup | version int |  | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_create | `POST /campaigns` | bsc_chat_followup | name string, kind enum, days int, product_id? int, category_id? int, body string, send_at string |  | 201 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_get | `GET /campaigns/{campaign_id}` | bsc_chat_followup |  |  | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_list | `GET /campaigns` | bsc_chat_followup |  | status, limit | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_results | `GET /campaigns/{campaign_id}/results` | bsc_chat_followup |  |  | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| Campaigns_schedule | `POST /campaigns/{campaign_id}/schedule` | bsc_chat_followup | version int |  | 200 | [campaigns.php](../../../plugins/bsc-chat/routes/campaigns.php) |
| ChannelSetup_checklist | `GET /channel-setup` | bsc_chat_configure |  |  | 200 | [channel-setup.php](../../../plugins/bsc-chat/routes/channel-setup.php) |
| ChannelSetup_saveWhatsappNumber | `PUT /channel-setup/whatsapp-number` | bsc_chat_configure | number string |  | 200 | [channel-setup.php](../../../plugins/bsc-chat/routes/channel-setup.php) |
| ChannelSetup_whatsappNumber | `GET /channel-setup/whatsapp-number` | bsc_chat_configure |  |  | 200 | [channel-setup.php](../../../plugins/bsc-chat/routes/channel-setup.php) |
| Channels_status | `GET /channels` | bsc_chat_configure |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Connection_verify | `POST /connection-check/verify` | bsc_chat_configure | channel enum, environment enum, purpose enum, confirm bool |  | 200 | [connection-check.php](../../../plugins/bsc-chat/routes/connection-check.php) |
| Control_summary | `GET /control` | bsc_chat_read |  |  | 200 | [control.php](../../../plugins/bsc-chat/routes/control.php) |
| Demand_lost | `GET /demand/lost` | bsc_chat_monitor |  | channel, from string, until string, days int | 200 | [demand.php](../../../plugins/bsc-chat/routes/demand.php) |
| Demand_objections | `GET /demand/objections` | bsc_chat_monitor |  | from string, until string, days int | 200 | [demand.php](../../../plugins/bsc-chat/routes/demand.php) |
| Extensions_confirm | `POST /extensions/{action}/confirm` | bsc_chat_read | reference string, quantity? int, option? string, version int, token string, key string |  | 200 | [extensions.php](../../../plugins/bsc-chat/routes/extensions.php) |
| Extensions_list | `GET /extensions` | bsc_chat_read |  |  | 200 | [extensions.php](../../../plugins/bsc-chat/routes/extensions.php) |
| Extensions_preview | `POST /extensions/{action}/preview` | bsc_chat_read | reference string, quantity? int, option? string |  | 200 | [extensions.php](../../../plugins/bsc-chat/routes/extensions.php) |
| Filters_delete | `POST /filters/delete` | bsc_chat_read | name string |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Filters_list | `GET /filters` | bsc_chat_read |  |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Filters_save | `POST /filters` | bsc_chat_read | name string, state? enum, tag? string, mine? bool, query? string |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Followups_cancel | `POST /followups/{job_id}/cancel` | bsc_chat_followup | Transfer |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Followups_list | `GET /followups` | bsc_chat_followup |  | cursor, limit, channel, status | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Followups_rules | `GET /rules` | bsc_chat_configure |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Followups_update | `PUT /rules` | bsc_chat_configure | Rules |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Identity_request | `POST /threads/{thread_id}/verify` | bsc_chat_reply | Version |  | 202 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_agents | `GET /agents` | bsc_chat_assign |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_assign | `POST /threads/{thread_id}/assign` | bsc_chat_assign | Claim |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_changes | `GET /changes` | bsc_chat_read |  | cursor, limit | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_get | `GET /threads/{thread_id}` | bsc_chat_read |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_handoff | `POST /threads/{thread_id}/handoff` | bsc_chat_reply | Transfer |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_history | `GET /threads/{thread_id}/messages` | bsc_chat_read |  | limit, before, sync | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_list | `GET /threads` | bsc_chat_read |  | cursor, limit, channel, state, query, mine | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_resolve | `POST /threads/{thread_id}/resolve` | bsc_chat_reply | Version |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_resume | `POST /threads/{thread_id}/resume` | bsc_chat_reply | Version |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_seen | `POST /threads/{thread_id}/read` | bsc_chat_read | Seen |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_send | `POST /threads/{thread_id}/messages` | bsc_chat_reply | TextInput |  | 202 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_snooze | `POST /threads/{thread_id}/snooze` | bsc_chat_reply | until int |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Inbox_tag | `POST /threads/{thread_id}/tags` | bsc_chat_reply | action enum, tag string |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Inbox_take | `POST /threads/{thread_id}/take` | bsc_chat_reply | Version |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Inbox_unsnooze | `POST /threads/{thread_id}/unsnooze` | bsc_chat_reply | confirm bool |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Knowledge_answer | `GET /knowledge/answer` | bsc_chat_read |  | question string, topic enum | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_close | `POST /knowledge/unanswered/{gap_id}` | bsc_chat_configure | state enum, entry_id? int |  | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_create | `POST /knowledge` | bsc_chat_configure | topic enum, title string, body string, source string, status enum, valid_from string, valid_until string, gap? int |  | 201 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_delete | `DELETE /knowledge/{entry_id}` | bsc_chat_configure | version int |  | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_gaps | `GET /knowledge/unanswered` | bsc_chat_read |  | cursor, limit, gap_state enum | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_get | `GET /knowledge/{entry_id}` | bsc_chat_read |  |  | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_list | `GET /knowledge` | bsc_chat_read |  | cursor, limit, topic enum, stage enum | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Knowledge_update | `POST /knowledge/{entry_id}` | bsc_chat_configure | topic enum, title string, body string, source string, status enum, valid_from string, valid_until string, gap? int, version int |  | 200 | [knowledge.php](../../../plugins/bsc-chat/routes/knowledge.php) |
| Notes_create | `POST /threads/{thread_id}/notes` | bsc_chat_notes | TextInput |  | 201 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Notes_list | `GET /threads/{thread_id}/notes` | bsc_chat_notes |  | limit, before | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Notify_preferences | `POST /notify/preferences` | bsc_chat_read | enabled bool, push bool, mail bool |  | 200 | [notify.php](../../../plugins/bsc-chat/routes/notify.php) |
| Notify_status | `GET /notify` | bsc_chat_read |  |  | 200 | [notify.php](../../../plugins/bsc-chat/routes/notify.php) |
| Notify_subscribe | `POST /notify/subscriptions` | bsc_chat_read | endpoint string, p256dh string, auth string |  | 200 | [notify.php](../../../plugins/bsc-chat/routes/notify.php) |
| Notify_unsubscribe | `POST /notify/subscriptions/delete` | bsc_chat_read | endpoint string |  | 200 | [notify.php](../../../plugins/bsc-chat/routes/notify.php) |
| Ops_pause | `POST /pause` | bsc_chat_configure | Pause |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Ops_status | `GET /health` | bsc_chat_monitor |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Playbook_draft | `POST /playbook/{intent}/draft` | bsc_chat_configure | tone enum, emoji enum, length enum, highlight list, priorities list, escalate list, restrict list, situations list, avoid list, ask list, context string, version int |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playbook_get | `GET /playbook/{intent}` | bsc_chat_configure |  |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playbook_list | `GET /playbook` | bsc_chat_configure |  |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playbook_preview | `POST /playbook/{intent}/preview` | bsc_chat_configure | tone enum, emoji enum, length enum, highlight list, priorities list, escalate list, restrict list, situations list, avoid list, ask list, context string |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playbook_publish | `POST /playbook/{intent}/publish` | bsc_chat_configure | version int |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playbook_unpublish | `POST /playbook/{intent}/unpublish` | bsc_chat_configure | number int |  | 200 | [playbook.php](../../../plugins/bsc-chat/routes/playbook.php) |
| Playground_save | `POST /playground/cases` | bsc_chat_configure | text string, channel enum, category enum, expect_route enum, critical bool |  | 201 | [playground.php](../../../plugins/bsc-chat/routes/playground.php) |
| Playground_state | `GET /playground` | bsc_chat_configure |  |  | 200 | [playground.php](../../../plugins/bsc-chat/routes/playground.php) |
| Playground_turn | `POST /playground/turn` | bsc_chat_configure | text string, channel enum, personality enum, guides enum, history list |  | 200 | [playground.php](../../../plugins/bsc-chat/routes/playground.php) |
| PracticeAdvice_turn | `POST /practice-ai/{run_id}/turn` | bsc_chat_simulate | event_id string, expected_version int, channel enum, text? string, catalog? enum, role? enum, action? string, allow_deepseek bool |  | 201 | [practice-advice.php](../../../plugins/bsc-chat/routes/practice-advice.php) |
| Privacy_list | `GET /threads/{thread_id}/consents` | bsc_chat_privacy |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Privacy_withdraw | `POST /threads/{thread_id}/withdraw` | bsc_chat_privacy | Withdrawal |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Providers_delete | `DELETE /providers/{provider}` | bsc_chat_configure | confirm bool |  | 200 | [providers.php](../../../plugins/bsc-chat/routes/providers.php) |
| Providers_generate | `POST /providers/encryption/generate` | bsc_chat_configure | confirm bool |  | 200 | [providers.php](../../../plugins/bsc-chat/routes/providers.php) |
| Providers_save | `PUT /providers/{provider}` | bsc_chat_configure | value string |  | 200 | [providers.php](../../../plugins/bsc-chat/routes/providers.php) |
| Providers_status | `GET /providers` | bsc_chat_configure |  |  | 200 | [providers.php](../../../plugins/bsc-chat/routes/providers.php) |
| QuickReplies_delete | `POST /quick-replies/{reply_id}/delete` | bsc_chat_configure | confirm bool |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| QuickReplies_list | `GET /quick-replies` | bsc_chat_reply |  | q string | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| QuickReplies_save | `POST /quick-replies` | bsc_chat_configure | shortcut string, body string, id? string, version? int |  | 200 | [inbox-tools.php](../../../plugins/bsc-chat/routes/inbox-tools.php) |
| Reports_export | `GET /reports/{kind}/export` | bsc_chat_configure |  | channel, from string, until string | 200 | [reports.php](../../../plugins/bsc-chat/routes/reports.php) |
| Reports_get | `GET /reports/{kind}` | bsc_chat_monitor |  | channel, from string, until string | 200 | [reports.php](../../../plugins/bsc-chat/routes/reports.php) |
| Sales_cancel | `POST /threads/{thread_id}/cart/cancel` | bsc_chat_sell | LinkInput |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_link | `POST /threads/{thread_id}/cart/link` | bsc_chat_sell | LinkInput |  | 201 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_orders | `GET /threads/{thread_id}/orders` | bsc_chat_orders |  | cursor, limit | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_quote | `GET /threads/{thread_id}/cart` | bsc_chat_sell |  |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_replace | `PUT /threads/{thread_id}/cart` | bsc_chat_sell | CartInput |  | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_search | `GET /products` | bsc_chat_sell |  | cursor, limit, query | 200 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Sales_share | `POST /threads/{thread_id}/cart/share` | bsc_chat_sell | Share |  | 202 | [Routes.php](../../../plugins/bsc-chat/src/Http/Routes.php) |
| Scripts_approve | `POST /script-sources/{source}/approve` | bsc_chat_configure | reference string |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_compare | `GET /scripts/{stage}/compare` | bsc_chat_configure |  | from int, to int | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_draft | `POST /scripts/{stage}/draft` | bsc_chat_configure | text string, sources list, version int |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_get | `GET /scripts/{stage}` | bsc_chat_configure |  |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_list | `GET /scripts` | bsc_chat_configure |  |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_preview | `POST /scripts/{stage}/preview` | bsc_chat_configure | text string, sources list |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_publish | `POST /scripts/{stage}/publish` | bsc_chat_configure | version int |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_retire | `POST /scripts/{stage}/retire` | bsc_chat_configure | version int |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_revert | `POST /scripts/{stage}/revert` | bsc_chat_configure | number int, version int |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Scripts_revoke | `POST /script-sources/{source}/revoke` | bsc_chat_configure | revoke bool |  | 200 | [scripts.php](../../../plugins/bsc-chat/routes/scripts.php) |
| Search_order | `GET /threads/{thread_id}/search-order` | bsc_chat_orders |  | query | 200 | [search.php](../../../plugins/bsc-chat/routes/search.php) |
| Simulation_advance | `POST /simulation/runs/{run_id}/advance` | bsc_chat_simulate | event_id string, expected_version int, seconds int |  | 201 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_command | `POST /simulation/runs/{run_id}/commands` | bsc_chat_simulate | event_id string, expected_version int, role enum, command enum, action? string, text? string, thread? string, campaign? string, channel? enum, paused? bool, version? int |  | 201 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_create | `POST /simulation/runs` | bsc_chat_simulate | scenario enum, seed? int |  | 201 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_delete | `DELETE /simulation/runs/{run_id}` | bsc_chat_simulate | confirm bool |  | 200 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_event | `POST /simulation/runs/{run_id}/events` | bsc_chat_simulate | event_id string, expected_version int, role enum, kind enum, thread string, script? string |  | 201 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_read | `GET /simulation/runs/{run_id}` | bsc_chat_simulate |  | after int | 200 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_scenarios | `GET /simulation/scenarios` | bsc_chat_simulate |  |  | 200 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Simulation_view | `GET /simulation/runs/{run_id}/read` | bsc_chat_simulate |  | path string, params string | 200 | [simulation.php](../../../plugins/bsc-chat/routes/simulation.php) |
| Team_roster | `GET /team` | bsc_chat_assign |  |  | 200 | [team.php](../../../plugins/bsc-chat/routes/team.php) |
| Team_settings | `POST /team/settings` | bsc_chat_assign | auto_assign bool, max_wait_seconds int |  | 200 | [team.php](../../../plugins/bsc-chat/routes/team.php) |
| Team_shift | `POST /team/shifts` | bsc_chat_assign | user_id int, timezone string, available bool, windows list |  | 200 | [team.php](../../../plugins/bsc-chat/routes/team.php) |
| Web_cartAdd | `POST /web/cart/items` | Pública · WebCartController | session string, key string, ticket string, confirm bool, price_cents int, product_id int, variation_id? int, variant_key? string, quantity? int |  | 200 | [web-cart.php](../../../plugins/bsc-chat/routes/web-cart.php) |
| Web_cartCheckout | `POST /web/cart/checkout` | Pública · WebCartController | session string, confirm? bool, key? string, after? int |  | 200 | [web-cart.php](../../../plugins/bsc-chat/routes/web-cart.php) |
| Web_cartOffer | `POST /web/cart/offer` | Pública · WebCartController | session string, product_id int, variation_id? int, variant_key? string, quantity? int |  | 200 | [web-cart.php](../../../plugins/bsc-chat/routes/web-cart.php) |
| Web_contact | `POST /web/contact` | Pública · WebChatController | session string, action string, phone? string, preference? string, consent? bool, consent_version? string, consent_hash? string |  | 200 | [web.php](../../../plugins/bsc-chat/routes/web.php) |
| Web_context | `POST /web/context` | Pública · WebCartController | session string, kind enum, id int |  | 200 | [web-cart.php](../../../plugins/bsc-chat/routes/web-cart.php) |
| Web_continue | `POST /web/continue` | Pública · WebChatController | session string, confirm? bool, key? string |  | 200 | [web.php](../../../plugins/bsc-chat/routes/web.php) |
| Web_nudge | `POST /web/nudge` | Pública · WebCartController | page enum, signal enum |  | 200 | [web-cart.php](../../../plugins/bsc-chat/routes/web-cart.php) |
| Web_open | `POST /web/sessions` | Pública · WebChatController | page string |  | 201 | [web.php](../../../plugins/bsc-chat/routes/web.php) |
| Web_poll | `POST /web/poll` | Pública · WebChatController | session string, after? int |  | 200 | [web.php](../../../plugins/bsc-chat/routes/web.php) |
| Web_send | `POST /web/messages` | Pública · WebChatController | session string, key string, text string |  | 202 | [web.php](../../../plugins/bsc-chat/routes/web.php) |
| Meta | GET /webhooks/whatsapp | Reto | — | hub.* | 200 | [WebhookController](../../../plugins/bsc-chat/src/Http/WebhookController.php) |
| Meta | POST /webhooks/whatsapp | Firma y cuenta | Sobre de Meta | — | 200 | [WebhookController](../../../plugins/bsc-chat/src/Http/WebhookController.php) |
| Meta | GET /webhooks/instagram | Reto | — | hub.* | 200 | [WebhookController](../../../plugins/bsc-chat/src/Http/WebhookController.php) |
| Meta | POST /webhooks/instagram | Firma y cuenta | Sobre de Meta | — | 200 | [WebhookController](../../../plugins/bsc-chat/src/Http/WebhookController.php) |
