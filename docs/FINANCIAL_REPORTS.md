# Financial reports and exports

The authenticated Reports page supports inclusive custom date ranges up to 366 days and filters for all data, income, expenses, savings, or budget limits, plus an optional expense-category filter. Every query is built from the authenticated user's Eloquent relationships.

## Reporting currency partitions

Each report is scoped to exactly one immutable transaction `base_currency` snapshot. The currency selector lists currencies represented in the chosen period and report type; it defaults to the user's current reporting-currency preference. Selecting a currency includes only records carrying that currency snapshot.

Records in other currencies are excluded from that report, not converted with today's reference rate and never summed with unlike currencies. This preserves historical reproducibility when a user's reporting preference changes. Income, expense and savings totals use `reporting_amount`; budget limits use the budget's own immutable `base_currency` snapshot and `amount`. All summary values, transaction rows, budget rows, CSV headings, PDF summaries and queued email PDF attachments identify the selected currency.

## Exports
- CSV includes a UTF-8 BOM. Text cells beginning with spreadsheet formula markers (=, +, @, or - after leading whitespace/control characters) are prefixed with an apostrophe.
- PDF includes a currency-labelled financial summary and transaction/budget rows, split across pages with page numbering by a dependency-free PDF renderer.
- Downloads are returned with private/no-store headers; no report contents are persisted to temporary files or written to logs.

## Email
Email delivery queues a PDF attachment through the configured Laravel mail transport. The attachment uses the same selected currency partition and labels as the on-screen report and downloads. Configure MAIL_* values and run a supervised queue worker in production. A queued confirmation means accepted by the queue, not delivered.

## Privacy and limits
All routes require authentication. Future dates and ranges longer than 366 days are rejected. Report queries remain scoped to the authenticated user. Do not put provider credentials or report contents in logs.
