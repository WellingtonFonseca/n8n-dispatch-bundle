# Log tab (step-by-step event log)

```json
{
  "what": "Settings > Plugins > N8N Dispatch > tab Log (next to Alertas and Mirror): a period (De / Até) and the buttons Baixar CSV / Baixar Excel. No table on screen: the file is meant to be sent in the chat to trace the order of the facts. Assets/js/plugin-log-tab.js moves the block (Resources/views/Integration/_event_log.html.twig) into its own tab; without the script the block stays under the first tab.",
  "writer": "Service/Log/EventLog (info / error). A write failure is logged and swallowed: the log never breaks a send, resend or job. URLs in the message are replaced by [url] (the webhook path is a secret). message is cut at 2000 characters.",
  "retention": "30 days (EventLogEntryRepository::KEEP_DAYS), pruned by the writer at most every 10 minutes. The request said 7 days; the code keeps 30.",
  "download": "route mautic_n8ndispatch.eventlog_download (/n8ndispatch/log/download), permission plugin:plugins:manage. CSV (streamed, UTF-8 BOM) caps at the newest 50000 rows; Excel at the newest 5000. When the cap cuts older rows, the first data row is a 'truncated' warning. Cells starting with = + - @ are neutralised (safeCell / StringValueBinder). No dates = everything kept. Dates use the system language's date format; a bad date answers 400.",
  "deploy": "new table: run mautic:plugins:reload (N8nDispatchBundle::onPluginUpdate). Before it the table is missing: code that reads it must survive (wiki/stack-mautic-traps.md)."
}
```

## Data dictionary

One row per logged step of a send path; created when a send, resend, n8n answer, poll, Mirror sync, alert or sweep step happens.

| table | column | meaning |
|---|---|---|
| n8n_dispatch_event_log | id | Identifier of the log row. |
| n8n_dispatch_event_log | created_at | Moment the step happened (UTC); set by EventLog when it writes. |
| n8n_dispatch_event_log | contact_id | Mautic contact (lead) the step was about; NULL means the step is not tied to one contact. |
| n8n_dispatch_event_log | dispatch_id | Dispatch the step belongs to; for the n8n answer it is the campaign log id (core's lead_event_log). TODO: dispatch_id for the other writers - only DispatchOutcomeRecorder was read. NULL means no dispatch. |
| n8n_dispatch_event_log | level | Severity of the step; values: info=normal step, error=failed step. |
| n8n_dispatch_event_log | message | Short human text of the step (ids, status, reason; URLs masked); NULL means no detail. |
| n8n_dispatch_event_log | source | Part of the flow that wrote the row; values: campaign, resend, email, n8n, poll, infobip, dialog, mirror, alert, sweep. |
| n8n_dispatch_event_log | step | Short name of what happened in that source (free text, up to 191 characters). |
