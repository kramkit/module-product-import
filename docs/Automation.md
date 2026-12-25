# Import automation

Open **System → Data Transfer → Product Import → Automation** to build an ordered sequence of import profiles and inspect integration health. The page requires Apply Imports permission and unrestricted import scope. It uses Magento cron, the Product Import queue and the existing guarded importer.

## Build and run a workflow

1. Select the import profiles, choose the source for each step and arrange the steps in the order they should run. A workflow can contain up to twelve steps on one website. Each starts after the preceding step has finished cleanly.
2. Select the number of retries. To enable recurring runs, enter a five-field cron expression in UTC, such as `15 6 * * MON-FRI` for 06:15 on weekdays. Fields are minute, hour, day of month, month and day of week. Expressions support lists, ranges, steps, English month and weekday abbreviations and Sunday as either 0 or 7. If both day fields are restricted, either field can match.
3. Review and save. The workflow records the reviewed revisions of the selected profiles and secondary-file profiles. Saving again records their current revisions. Profile changes, new approval requirements and guarded write failures stop the sequence for review.
4. Select **Queue Saved Workflow** for an immediate request to Magento cron. See **Recent Workflow Runs** for the workflow status, links to individual import reports and any notification results.

The scheduler starts at most one active run per workflow. If the worker missed UTC occurrences or a previous run is still active, the scheduler coalesces prior occurrences when it next starts that workflow. An existing profile's interval schedule and incoming trigger are independent. Use distinct schedules if both are intended. Workflow steps determine the next import in a sequence, and existing profile companion bindings run through the normal import-completion event.

## Local files

**Configured profile source** uses the selected profile's standard inbox or supplier connection. For a local file mask, select **All files matching a mask** or **Newest file matching a mask**. The profile must use a local inbox. A mask is a single filename pattern, with `*` or `?` as needed and the same extension as the profile filename. For example, a `stock.csv` profile can use `stock-*.csv`.

Configured connections refresh the profile inbox using the existing transport. An unsuccessful download leaves the current inbox file in place. A successful download updates the inbox before the import guards inspect the delivery. If a guard blocks the import, the report and catalog are governed by the import result while the inbox contains the downloaded delivery. Masked steps read from their dedicated directories and leave the standard profile inbox available.

Each step has a dedicated private inbox. The directory shown in the workflow editor resolves to:

```text
var/import/kramkit_product_import/automation/<workflow-id>/<step-number>/inbox/
```

Create the directory for the intended Magento filesystem user. Publish complete regular files by atomic rename from a staging name outside the mask. Use unique filenames with the source's original modification times and give the worker access to the inbox and its parent directory. Linked files, unexpected file types and path components in masks are rejected. Step numbers are positional, so verify the delivery paths after moving steps.

All-file steps select up to 25 matches, oldest first, breaking equal times by filename. The newest mode selects the single most recent eligible match. A completed masked step records the last processed modification time and filename. Earlier and equal deliveries stay outside the next selection. This preserves order when files remain in the inbox. Save the profile and mask for a new stream deliberately if its delivery naming or timestamps change.

Enable **Move processed files to the archive** for a masked step to move each successful delivery to the sibling `processed/` directory. Archive names start with the workflow run ID and the file's position. A repeated identical delivery is eligible for archiving only when its existing import report proves it was accepted cleanly. Shadow comparisons leave source files in the inbox. A blocked, cancelled or incomplete import leaves its delivery available for review. Maintain archive retention and free disk space as part of your deployment. The workflow's archive is separate from the import runner's temporary snapshots.

## Recovery

Magento can continue interrupted import work at the original runner checkpoint. A workflow keeps its own queue receipt, reviewed profile revision, selected files and exact progress between steps. Recognized transient supplier connection failures, busy imports, missing masked files and recoverable archive failures retry with delays of 1, 2, 4, 8 and 16 minutes up to the configured allowance. An archive retry does not repeat the catalog write.

Validation blocks, stale profiles, quarantined rows, partial writes and exhausted connection or archive retries hold the recurring schedule for review. Open the linked import report to reconcile applied rows and diagnose the reason. Save the reviewed workflow again to restore its recurring schedule. A missing first-step delivery ends quietly after its retry allowance. When a later masked step is missing, publish the delivery and choose **Resume from Missing File** on the latest waiting run. The continuation starts from that step and keeps the previous reports.

An intentionally paused import stays paused. Use the import report or the workflow's **Stop Run** action to cancel it. The workflow stops at the next import checkpoint and holds the schedule. Previously applied records remain visible in the linked report. Shadow profiles stay read-only. Profiles requiring approval by two operators cannot make unattended workflow writes.

## Notifications and integration health

Channels are opt-in per workflow. Email uses Magento's General Contact sender. Telegram requires a dedicated bot token and chat ID or username. Slack uses an Incoming Webhook URL. A generic Webhook receives a small HTTPS JSON POST with the event identifier, workflow ID, run ID and outcome. Requests carry an `Idempotency-Key` header using the run's event identifier. HTTP destinations must resolve to public network addresses, and the notifier does not follow redirects. Notification settings are encrypted on save and displayed as configured without revealing their values. Turn off a channel to clear its saved destination.

Selected channels receive failure and stop outcomes. Select **Also notify after successful runs** to include completed runs. Open the run's notification column to see the result for each channel. A notification whose delivery could not be confirmed is recorded separately from the import outcome, and an uncertain delivery is not sent again automatically.

**Integration Health** shows import profile activity, queue progress, configured triggers and companion bindings, connection aliases, and supplier freshness against each supplier's own threshold. Supplier status includes stale, disabled, outage and awaiting a snapshot. Connection status is based on saved configuration, and opening the page does not contact providers. Use the connection's existing test or the import run report for transport evidence. Native workflow run and notification history is kept for 30 days.

## Verification in a disposable environment

Run the standalone calendar and file checks with `php Test/Automation/Standalone.php` from the module directory. After installing and upgrading a disposable Magento store, run `PRODUCT_IMPORT_TEST_STORE=disposable php app/code/KramKit/ProductImport/Test/Automation/Acceptance.php` from Magento's root, adjusting the module path for Composer installations. The acceptance test drives the local worker and leaves notification providers untouched.
