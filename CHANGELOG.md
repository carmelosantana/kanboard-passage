# Changelog

## 0.2.0 — 2026-12-19

- Agents can read trips, plan them, add and edit stops, mark bookings and create booking tasks over MCP with
  `passage_read` and `passage_write`. Needs McpServer 0.7.0.
- Replaying an upgrade skips existing search columns and avoids rebuilding the search text.

## 0.1.0 — 2026-12-13

- Plan trips in a project and add flights, trains, stays and plans, each at the local time and time zone where it happens.
- Read the timeline grouped by local day, with the next stop first, the stay that covers each night and +1 day arrivals.
- See what is still to book, mark a booking in one tap, or turn it into a task due at departure; a closed task settles it.
- Edit stops, remove them with Undo, archive and delete trips.
- Find trips from the Switchboard palette and read them through a personal Kanboard API token.
- A booking task is linked only by the ID Kanboard returns or the stop's own reference; an interrupted creation asks
  you to check the board and link the task by number.
- Search matches accented capitals on every supported database, and times stay in a stop's zone after PHP renames it.
