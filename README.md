## AppleCare module

This module requires Apple Business Manager or Apple School Manager API (AxM) credentials. For directions, see [Create an API account in Apple School Manager](https://support.apple.com/guide/apple-school-manager/create-an-api-account-axm33189f66a/web). The directions are similar for ABM.

### Features

* Automatic client check-in about once an hour. The server calls Apple when the last completed fetch is older than APPLECARE_SYNC_INTERVAL_DAYS (default is 7) plus 0–11 hours from the serial
* Manual sync options (individual device or bulk)
* Real-time progress tracking on admin page
* Multi-organization support via machine group key or Munki ClientID prefixes
* Intelligent rate limiting with HTTP 429 handling
* Comprehensive device information (model, color, MAC addresses, etc.)
* Tracks multiple AppleCare plan types
* Primary plan identification with start and end dates

### Configuration

Add your Apple Business Manager or Apple School Manager (AxM) credentials to `.env`.

Use [Bart Reardon's create_client_assertion.sh](https://github.com/bartreardon/macscripts/blob/master/AxM/create_client_assertion.sh) to generate a **client assertion** (signed JWT). That script is not shipped in this module. Set `APPLECARE_CLIENT_ASSERTION` in `.env` to the generated string.

- **Client assertion:** Valid for up to **180 days** from creation. Generate a new assertion and replace the value in `.env` before it expires (`exp`).
- **Access token:** Valid for about an hour. The module obtains this automatically when syncing.

To check expiry dates, go to **Admin → Update AppleCare data**. The page shows only the configured assertion variable names and expiry dates, never the JWT itself.

Alternatively, run this on the host containing `.env`:

```bash
grep APPLECARE_CLIENT_ASSERTION= .env | python3 decode_client_assertion_exp.py --env
```

Prefer `--env` or a file path to keep the JWT out of process listings.

For more details, see [Using the new API for Apple Business/School Manager](https://bartreardon.github.io/2025/06/11/using-the-new-api-for-apple-business-school-manager.html).

**Single Organization:**

```bash
# API URL - Choose based on your organization type:
# Apple School Manager: https://api-school.apple.com/v1/
# Apple Business Manager: https://api-business.apple.com/v1/
APPLECARE_API_URL=https://api-school.apple.com/v1/
APPLECARE_CLIENT_ASSERTION="Your Assertion String"
APPLECARE_RATE_LIMIT=25  # Optional. 25 is the maximum and the default. A higher value is treated as 25. A lower value is kept.
APPLECARE_SYNC_INTERVAL_DAYS=7  # Optional. Days between Apple API fetches for a client check-in. The default is 7. Each serial also waits an extra 0–11 hours.
```

**Multiple Organizations:**

The module supports multiple organizations by matching either the machine group key prefix or the Munki ClientID prefix (before first hyphen) with org-specific environment variables. This allows different devices to use different Apple Business/School Manager accounts.

**How it works:**
The module uses a priority-based lookup system:

1. **First Priority: Machine Group Key** - Looks up the machine group key from `munkireportinfo.passphrase` for the device
   - Extracts the prefix before the first hyphen (e.g., `6F730D13-451108-AC457…` → `6F730D13`)
   - Looks for org-specific env vars: `6F730D13_APPLECARE_API_URL` and `6F730D13_APPLECARE_CLIENT_ASSERTION`
   - If machine group key exists but config vars are empty, falls back to ClientID

2. **Second Priority: Munki ClientID** - If machine group key not found or config vars empty:
   - Looks up the Munki `ClientIdentifier` for the device
   - Extracts the prefix before the first hyphen (e.g., `org1-device` → `ORG1`)
   - Looks for org-specific env vars: `ORG1_APPLECARE_API_URL` and `ORG1_APPLECARE_CLIENT_ASSERTION`

3. **Third Priority: Default Config** - Falls back to `APPLECARE_API_URL` and `APPLECARE_CLIENT_ASSERTION` if org-specific config is not found

**Example:**

**Using Machine Group Key:**
If a device has machine group key `6F730D13-451108-AC457…` in `munkireportinfo.passphrase`:
```bash
# Organization 1 (using machine group key prefix)
6F730D13_APPLECARE_API_URL=https://api-school.apple.com/v1/
6F730D13_APPLECARE_CLIENT_ASSERTION="Org1 Assertion"
```

**Using Munki ClientID:**
If a device has Munki ClientID `org1-device123`:
```bash
# Organization 1 (using ClientID prefix)
ORG1_APPLECARE_API_URL=https://api-school.apple.com/v1/
ORG1_APPLECARE_CLIENT_ASSERTION="Org1 Assertion"
```

**Complete Example with Fallback:**
```bash
# Default (fallback)
APPLECARE_API_URL=https://api-school.apple.com/v1/
APPLECARE_CLIENT_ASSERTION="Default Assertion"

# Organization 1 (machine group key prefix)
6F730D13_APPLECARE_API_URL=https://api-school.apple.com/v1/
6F730D13_APPLECARE_CLIENT_ASSERTION="Org1 Assertion"

# Organization 2 (ClientID prefix)
ORG2_APPLECARE_API_URL=https://api-business.apple.com/v1/
ORG2_APPLECARE_CLIENT_ASSERTION="Org2 Assertion"
```

**Notes:**
* Prefix matching is case-insensitive (e.g., `org1`, `ORG1`, `Org1` all match `ORG1_*` env vars)
* Machine group key is stored in `munkireportinfo.passphrase` column
* If a device's key/ClientID doesn't have a hyphen, the entire value is used as the prefix
* Tokens are cached per organization to avoid regenerating them for each device
* Machine group key matching takes precedence over ClientID matching

Add `applecare` to the `Modules` section in your `.env` file.

**Optional: Reseller Name Mapping**

The module can translate reseller IDs (from `purchase_source_id`) to readable names using a YAML configuration file. Create `local/module_configs/applecare_resellers.yml`:

```yaml
# Maps purchase_source_id values to readable reseller names
# Note: Keys must be quoted to ensure proper parsing with PHP 8.1+
'1A2B3C': 'Reseller Company Name'
'4D5E6F': 'Another Reseller Inc'
'789ABC': 'Example Reseller'
'DEF123': 'Apple Retail Business'
# Add more reseller mappings as needed
```

When configured, reseller names will be displayed instead of IDs in the AppleCare tab and listings. Matching is case-insensitive.

**Important:** All reseller ID keys must be quoted (e.g., `'1A2B3C'` instead of `1A2B3C`) to ensure compatibility with PHP 8.1+ and prevent type mismatch issues.

### Syncing

**Automatic Syncing (Recommended):**

Clients upload this module about once an hour. The server calls Apple only when that serial has never had a completed fetch, or the last one is older than `APPLECARE_SYNC_INTERVAL_DAYS` (default is 7) plus 0–11 hours hashed from the serial. An org prefix can override the days, for example `6F730D13_APPLECARE_SYNC_INTERVAL_DAYS`. A saved coverage record and an HTTP 404 both count as a completed fetch. A 429 or other failure does not, so the next hourly upload tries again. Admin and CLI syncs are not gated by this interval. 

**Manual Syncing Options:**

1. **Individual Device**: Navigate to client detail page → AppleCare tab → Click "Sync Now" button. Syncs only that device and takes a few seconds.

2. **Bulk via Admin Page**: Navigate to Admin → Update AppleCare data → Click "Run AppleCare Sync". Shows real-time progress bar with device counts and sync output. **Note:** Large syncs (100+ devices) may timeout due to PHP execution limits. Use CLI script for large syncs.

3. **Bulk via CLI Script**: Run `php sync_applecare.php` from command line. Recommended for large syncs or scheduled automation. Can be scheduled with cron or other task schedulers.

### Admin Page Features

The AppleCare admin page (`Admin` → `Update AppleCare data`) includes:

* **System Status Panel**: API URL and Client Assertion configuration status, rate limit setting, masked API URL display
* **Exclude Existing Records Option**: Checkbox to exclude devices that already have AppleCare records from bulk sync. Useful for syncing only new devices or devices that haven't been synced yet. Device count updates dynamically based on checkbox state.
* **Sync Progress Tracking**: Real-time progress bar, device counts, estimated time remaining, color-coded sync output (green: success, yellow: warnings, red: errors), completion summary
* **Rate Limiting**: After every Apple API call, including the OAuth token, the sync waits `60 / APPLECARE_RATE_LIMIT` seconds. 25 requests per minute is the maximum and the default (2.4 seconds). A higher `APPLECARE_RATE_LIMIT` is treated as 25. A lower value is kept. A cached token is not a call. A device in Apple Business Manager is 3 calls. A device that is not in the organization is 1 call. On HTTP 429 the sync retries that device after 15 seconds, then 30, then 60, or longer when Apple's `Retry-After` is higher.

### Client Detail Page Features

* **AppleCare Tab**: Displays coverage records and device information, "Sync Now" button, "Last fetched" timestamp, links to listings/reports
* **Detail Widgets**: AppleCare Detail Widget (coverage summary) for device summary tab

### Table Schema

Based on [AppleCareCoverage.Attributes](https://developer.apple.com/documentation/appleschoolmanagerapi/applecarecoverage/attributes-data.dictionary) and [OrgDevice.Attributes](https://developer.apple.com/documentation/appleschoolmanagerapi/orgdevice/attributes-data.dictionary).

#### Core Fields

* id - VARCHAR(255) - Primary key. **Unique** identifier for each coverage record, provided by the Apple Business/School Manager API (e.g., "H2WH10KXXXXX", "TW1C6LYF46"). Each coverage record from Apple has a unique ID. This is NOT an auto-incrementing integer - it's the coverage ID returned by Apple's API.

* serial_number - VARCHAR(255) - Serial number of the device. Indexed. **NOT unique** - a single device can have multiple coverage records (e.g., Limited Warranty + AppleCare+), each with its own unique `id`.
* description - VARCHAR(255) - Description of device coverage. Nullable.
* status - VARCHAR(255) - The current status of device coverage. Possible values: 'ACTIVE', 'INACTIVE'. Nullable, indexed.
* startDateTime - DATETIME - Date when coverage period commenced. Nullable.
* endDateTime - DATETIME - Date when coverage period ends for the device. This field isn't applicable for AppleCare+ for Business Essentials. Nullable, indexed.
* contractCancelDateTime - DATETIME - Date when coverage contract was canceled. Nullable.
* agreementNumber - VARCHAR(255) - Agreement number associated with device coverage. This field isn't applicable for Limited Warranty and AppleCare+ for Business Essentials. Nullable.
* paymentType - VARCHAR(255) - Payment type of device coverage. Possible values: 'ABE_SUBSCRIPTION', 'PAID_UP_FRONT', 'SUBSCRIPTION', 'NONE'. Nullable.
* isRenewable - BOOLEAN - Indicates whether coverage renews after endDateTime for the device. This field isn't applicable for Limited Warranty. Default: false.
* isCanceled - BOOLEAN - Indicates whether coverage is canceled for the device. This field isn't applicable for Limited Warranty and AppleCare+ for Business Essentials. Default: false.
* is_primary - BOOLEAN - Flag indicating the primary coverage plan for a device (the plan with the latest end date). Default: 0, indexed.
* coverage_status - VARCHAR(20) - Calculated coverage status. Possible values: 'active', 'expiring_soon', 'inactive'. Nullable, indexed.
* last_updated - BIGINT - The last time Apple updated this record in Apple Business/School Manager (from API's updatedDateTime). Nullable.
* last_fetched - BIGINT - The last time this serial number was checked using the API. Nullable.
* sync_in_progress - BOOLEAN - Internal flag to prevent concurrent syncs for the same device. Default: 0.

#### Device Information Fields (from Apple Business Manager API)

* model - VARCHAR(255) - Device model name. Nullable.
* part_number - VARCHAR(255) - Device part number. Nullable.
* product_family - VARCHAR(255) - Product family (e.g., "Mac", "iPad"). Nullable.
* product_type - VARCHAR(255) - Product type identifier. Nullable.
* color - VARCHAR(255) - Device color. Nullable.
* device_capacity - VARCHAR(255) - Device storage capacity. Nullable.
* device_assignment_status - VARCHAR(255) - Device assignment status (e.g., "ASSIGNED", "UNASSIGNED"). Nullable, indexed.
* mdm_server - VARCHAR(255) - MDM server assignment from Apple Business Manager API. Nullable, indexed.
* purchase_source_type - VARCHAR(255) - Purchase source type (e.g., "RESELLER", "DIRECT"). Nullable, indexed.
* purchase_source_id - VARCHAR(255) - Purchase source identifier (reseller ID). Nullable.
* order_number - VARCHAR(255) - Order number. Nullable.
* order_date - DATETIME - Order date. Nullable.
* added_to_org_date - DATETIME - Date when device was added to organization. Nullable.
* released_from_org_date - DATETIME - Date when device was released from organization. Nullable.
* wifi_mac_address - VARCHAR(255) - Wi-Fi MAC address. Nullable.
* ethernet_mac_address - VARCHAR(255) - Ethernet MAC address(es), comma-separated if multiple. Nullable.
* bluetooth_mac_address - VARCHAR(255) - Bluetooth MAC address. Nullable.

#### Indexes

* Primary key: `id`
* Single column indexes: `serial_number`, `status`, `endDateTime`, `is_primary`, `coverage_status`, `device_assignment_status`, `mdm_server`, `purchase_source_type`
* Composite indexes: `(serial_number, status)`, `(serial_number, is_primary)`

### Troubleshooting

**Sync not triggering automatically:**
* Verify the client script is installed: Check for `/usr/local/munkireport/preflight.d/applecare`
* Check client logs for "Running applecare" and "Requesting applecare" messages
* Verify the plist exists: `/usr/local/munkireport/preflight.d/cache/applecare.plist` and that `checkin_timestamp` is recent. The server still skips the Apple call until `APPLECARE_SYNC_INTERVAL_DAYS` plus that serial's 0–11 hours have passed

**HTTP 40x errors during sync:**
* Verify API credentials are correct
* Check that the serial number exists in Apple Business/School Manager
* Review server error logs for detailed error messages

**Rate limit issues:**
* The sync sends requests at `APPLECARE_RATE_LIMIT`. 25 per minute is the maximum and the default. A higher setting is ignored. A lower setting is kept
* A device not in Apple Business Manager counts as 1 request. The sync does not pause it as if it used 3
* Run bulk syncs during off-hours
* Use the CLI script for large syncs to avoid PHP timeout limits

**Sync progress not updating:**
* Ensure you keep the admin page open during sync (closing the page stops the sync)
* For large syncs, use the CLI script instead of the web interface
