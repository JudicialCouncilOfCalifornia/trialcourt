# Santa Clara Remote Hearings link refresh

Draft for TCI-1408. Confirm that Remote Hearings is the page Sabrina reported, and complete the QA walkthrough before sharing this procedure with court staff.

## QA walkthrough

1. Sign in to Santa Clara QA with the intended court staff account and open **JCC Migrate Source UI** at `/admin/structure/migrate/jcc_migrate_source_ui`. If access is denied or **Remote Hearings** is unavailable, record the blocker for the site administrator.
2. Select **url** as the source type and **Remote Hearings** under **URL Sources**. Confirm the **Stored Source** is the approved QA JSON feed, or enter its full HTTPS URL in **URL for the source**.
3. Before importing, record the current AM and PM link destinations for a hearing in the fixture. Use a fixture whose `subject` matches the source identifier of an already imported QA hearing and whose meeting URLs differ from the current ones.
4. Select **Run Migration** and **Update existing records**, then click **Execute**. Check the import results for errors.
5. Open `/remote-hearings` and confirm the expected AM and PM link destinations, where present. Verify the hearing still appears once. Repeat the same import and confirm it leaves the same destinations and record count.

The import maps other hearing fields as well as the URLs, so use a complete fixture from the approved feed. Once QA confirms the workflow and staff access, use the verified source location and screen labels in the court-facing instructions.
