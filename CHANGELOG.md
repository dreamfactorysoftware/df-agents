# Changelog

All notable changes to `dreamfactory/df-agents` are documented here.

## [Unreleased]

### Rules: who gets what, on one page
- `no_rows` in `GET system/request_log` names the covered columns a filter or a link used in a call that found nothing. Needs the new migration.
- `none_fields` in `GET system/request_log` names the personal columns of a call that came back without a value. Needs the new migration.
- `meta.recorded_since` of `GET system/request_log` says since when calls, refused calls and answered columns are recorded, and `view=recorded` says only that. Data Masking and its reports take the same times.
- `GET system/request_log?view=week` counts the calls of the last days per caller and table, or per API or day, answered ones by what they did, and refused, limited and failed ones.
- `agents:count-days`, every five minutes by the scheduler, keeps this count, so that the answer does not read every call. Without a scheduler the newest calls are read from the log itself.
- Tool calls in `view=tools` say in `asked` what the tool was asked for: fields, the columns and operators of a filter with "?" for each value, order and limit. Needs the new migration.
- The error of a tool call holds the message of the server's answer instead of the whole answer.
- `meta.views` of `GET system/request_log` lists the views the server has.
- The daily tries of the rules do not count as activity of an agent.
