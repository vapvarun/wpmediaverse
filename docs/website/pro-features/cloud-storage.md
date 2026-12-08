# Cloud Storage

> **PRO** - Requires MediaVerse Pro. This feature is not in the free plugin.

Stop storing media on your web server - offload your public photos and videos to Amazon S3, BunnyCDN, Cloudflare R2 or DigitalOcean Spaces for faster delivery, lower server load, and global CDN performance.

## Pluggable Storage Architecture

MediaVerse separates **where media records live** (always in your WordPress database) from **where files are stored** (this server, S3, BunnyCDN, Cloudflare R2 or DigitalOcean Spaces). Every upload goes through one storage driver, which means:

- **Switch drivers anytime** - Change from local to S3 in one setting. Existing files continue to serve from their original location; new uploads go to the new driver.
- **Build your own driver** - Developers can register custom drivers (for example Google Cloud Storage or Wasabi). See [Custom Storage Drivers](../developer-guide/custom-storage-drivers.md).
- **Private media stays protected** - Private and members-only media is kept on your server and served through MediaVerse with a permission check, never from a public CDN.
- **No lock-in** - Media metadata stays in your WordPress database regardless of storage driver. Switch providers without losing any data.

## Why Use Cloud Storage

- Your WordPress server no longer stores or serves media files - reducing disk usage and bandwidth costs
- Files are served from edge locations closest to each visitor, so images load faster worldwide
- Every cloud driver scales to millions of files without any WordPress configuration changes
- Private media stays on your server and is checked against the viewer's permission on every request

---

## How Media Serving Works in 1.4.0

### Location-based serving

Each media item is served from **where it is actually stored**, based on its storage location and privacy setting at the time of the request. The active storage driver setting only controls where new uploads go - it does not affect files that were uploaded previously.

This means:

- Switching the active driver (for example, from local to S3) does not break any existing media. Files already on S3 keep serving from S3. Files on local disk keep serving through the plugin's `/serve` route.
- Enabling a cloud integration for the first time does not affect older uploads - they continue working as before.
- Public media stored on cloud serves **directly from the CDN** (no WordPress request involved). Local media serves through the plugin's `/serve` proxy route.

### Private media stays local

Only **public, published and approved** media is eligible for cloud storage. Media with any other privacy setting, and anything held for review or rejected, (members-only, friends-only, private, or group) is always stored on the local server disk. This applies to the original file, all thumbnails, and all generated image variants (WebP, AVIF).

There is effectively one storage location per media item at any time: either cloud (for public media) or local (for everything else).

### Per-request access check for private media

Every request to the `/serve` route for non-public media re-verifies the requesting user's view permission (`can_view`). A signed URL does not act as a transferable bearer token for private media. If the viewer no longer has access, the request returns 403 - even with a valid, unexpired signed URL. Public media uses bearer-style URLs (cacheable and shareable) because they carry no access restriction.

### Cloudflare R2 requires a public domain

If you use Cloudflare R2 and have **not** configured a public domain (r2.dev subdomain or custom domain) on your bucket, MediaVerse will not emit the raw `*.r2.cloudflarestorage.com` API URL. That endpoint is never publicly readable. Instead, the plugin falls back to serving the file from the local copy via `/serve`.

To enable true CDN serving from R2, configure a public domain for your bucket in the Cloudflare R2 dashboard (either the r2.dev subdomain or your own custom domain), then enter that hostname in the **Public Domain** field in Storage settings.

### "Serve public cloud media directly" setting retired

The **Serve public cloud media directly** checkbox (`mvs_cloud_direct_public_urls`) has been removed from the settings UI in 1.4.0. Direct CDN serving for public cloud media is now automatic. You do not need to enable any toggle. The underlying option is retained in the database for back-compatibility, but it has no effect on serving behavior.

If you had this checkbox enabled before upgrading, no action is needed - behavior is the same or better.

---

## Setting Up Amazon S3

1. Log into your [AWS Console](https://console.aws.amazon.com/) and create an S3 bucket
2. Create an IAM user with the required permissions (see IAM Policy below) and save the access key and secret key
3. In WordPress, go to **MediaVerse > Settings > Storage**
4. Set **Where files are stored** to **Amazon S3**
5. Enter your **Bucket Name**, **Region**, **Access Key ID**, and **Secret Access Key**
6. If you use CloudFront or a custom domain, enter the hostname in the **CloudFront / CDN Domain (optional)** field
7. Click **Save Changes**, then click **Test S3 Connection** - MediaVerse Pro uploads a small test file and deletes it again to confirm the credentials work
8. All new public uploads now go to S3

![Amazon S3 fields on the Storage tab](../images/settings-storage-s3.webp)

## Setting Up BunnyCDN

BunnyCDN needs two things in your Bunny account: a **Storage Zone** (where the files live) and a **Pull Zone** (the public address that serves them). You then copy four values into MediaVerse. The steps below show where each value is in the Bunny dashboard.

### Step 1. Create the Storage Zone

1. In the [Bunny dashboard](https://dash.bunny.net/storage) open **Storage** and click **Add Storage Zone**
2. Enter a **Storage zone name** (letters, numbers and dashes). This is value 1, **Storage Zone Name**

![Bunny dashboard: Add storage zone with the name field](../images/bunny-add-storage-zone.webp)

3. Under **Main storage region** pick where your visitors are (for example **Frankfurt (DE)**). This is value 2, **Storage Region**. Remember it: Bunny refuses uploads if the region in MediaVerse differs
4. Click **Add Storage Zone**. You can leave replication regions off

![Bunny dashboard: Main storage region](../images/bunny-storage-region.webp)

### Step 2. Create the Pull Zone

1. Open **CDN** and click **Add Pull Zone**
2. Enter a **Pull Zone name** and set **Origin type** to **Storage Zone**
3. Choose the storage zone you created, then click **Add Pull Zone**

![Bunny dashboard: Add pull zone with Storage Zone as origin](../images/bunny-add-pull-zone.webp)

4. On the pull zone, open **General > Hostnames**. The address ending in `.b-cdn.net` is value 3, **Pull Zone Hostname**. Copy it without `https://`. If you add your own domain here, use that instead

![Bunny dashboard: pull zone Hostnames](../images/bunny-pull-zone-hostname.webp)

### Step 3. Copy the storage password

Open **Storage**, your zone, then **Access**. Copy the **Password** (the read-write one). Do not use **Read-only password**, which cannot upload. This is value 4, **Storage Zone Password**.

![Bunny dashboard: storage zone Access page with the Password](../images/bunny-storage-password.webp)

### Step 4. Optional: the Account API Key

Without it everything works, but a photo you make private or take down can stay reachable at the CDN until Bunny's cache expires. With it, MediaVerse clears that photo from the cache straight away. Open **Account Settings > API** and copy the **API Key**. It is a different key from the storage password.

![Bunny dashboard: Account API key page](../images/bunny-account-api-key.webp)

### Step 5. Enter the values in MediaVerse

1. In WordPress go to **MediaVerse > Settings > Storage**
2. Set **Where files are stored** to **BunnyCDN**
3. Fill in **Storage Zone Name**, **Storage Zone Password**, **Storage Region**, **Pull Zone Hostname** and, if you have it, **Account API Key**
4. Click **Save Changes**

![MediaVerse Storage settings with the BunnyCDN fields](../images/bunny-plugin-settings.webp)

### Step 6. Test the connection

Click **Test BunnyCDN Connection**. It checks three things one by one and tells you what to fix:

- **Storage zone**: uploads and removes a small test file. If this fails, check the zone name, that you used the read-write Password, and the Storage Region.
- **Pull zone**: fetches that test file through your hostname. If this fails, the hostname is wrong or the pull zone's origin is not this storage zone.
- **Account API Key**: confirms the key, or tells you cache clearing is off when it is empty.

![Test BunnyCDN Connection showing three green checks](../images/bunny-test-connection.webp)

Once the first two pass, new public uploads go to BunnyCDN. Use **Move media to cloud** (see below) to send the ones you already have.

### What happens when a photo stops being public

If you make a photo private, or it is rejected, flagged or trashed, MediaVerse brings its files back to your server and deletes the CDN copies. With an Account API Key it also clears them from the CDN cache, so the old link returns "not found" at once. If the cloud is briefly unreachable, MediaVerse retries.

## Choosing a Storage Driver

Go to **MediaVerse > Settings > Storage** and set **Where files are stored**. The value is stored in the `mvs_storage_driver` option. The first choice, **This server (WordPress uploads)**, needs no Pro.

| Value | Driver |
|-------|--------|
| `local` | Default WordPress uploads directory (no Pro required) |
| `s3` | Amazon S3 |
| `bunnycdn` | BunnyCDN |
| `r2` | Cloudflare R2 |
| `dospaces` | DigitalOcean Spaces |

Only one driver is active at a time. Switching drivers does not move existing files by itself - previously uploaded files remain at their original URLs and continue to serve from their original location. To move them, use the Storage Management panel described below.

---

## Amazon S3

### Settings

| Option | Option Key | Description |
|--------|-----------|-------------|
| Bucket Name | `mvs_pro_s3_bucket` | The name of your S3 bucket |
| Region | `mvs_pro_s3_region` | Pick your AWS region from the list. The first entry, US East (N. Virginia), `us-east-1`, is the default |
| Access Key ID | `mvs_pro_s3_access_key` | Your AWS IAM access key ID |
| Secret Access Key | `mvs_pro_s3_secret_key` | Your AWS IAM secret access key |
| CloudFront / CDN Domain (optional) | `mvs_pro_s3_cdn_domain` | Optional CloudFront or custom domain for file URLs. Leave empty to use the direct S3 URL |
| CloudFront Distribution ID (clear the cache) | `mvs_pro_s3_cloudfront_distribution_id` | Optional. The ID of the CloudFront distribution in front of the bucket, for example `E2ABC123XYZ`. With it, taking a photo down or making it private also clears it from the CloudFront cache straight away; without it the old link keeps working until the cache expires. The access key needs `cloudfront:CreateInvalidation`. Added in 2.8.0 |

### Storing Credentials in wp-config.php

Instead of saving credentials to the database, define them as constants in `wp-config.php`:

```php
define( 'MVS_PRO_AWS_ACCESS_KEY', 'AKIAIOSFODNN7EXAMPLE' );
define( 'MVS_PRO_AWS_SECRET_KEY', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY' );
```

When these constants are defined, MediaVerse Pro uses them instead of the database values. The other drivers have matching constants:

| Driver | Constants |
|--------|-----------|
| BunnyCDN | `MVS_PRO_BUNNY_API_KEY` |
| Cloudflare R2 | `MVS_PRO_R2_ACCESS_KEY`, `MVS_PRO_R2_SECRET_KEY`, `MVS_PRO_R2_PURGE_TOKEN` |
| DigitalOcean Spaces | `MVS_PRO_DO_ACCESS_KEY`, `MVS_PRO_DO_SECRET_KEY`, `MVS_PRO_DO_PURGE_TOKEN` |

### Required IAM Policy

Your IAM user needs at minimum:

```json
{
  "Effect": "Allow",
  "Action": [
    "s3:PutObject",
    "s3:GetObject",
    "s3:DeleteObject",
    "s3:ListBucket"
  ],
  "Resource": [
    "arn:aws:s3:::your-bucket-name",
    "arn:aws:s3:::your-bucket-name/*"
  ]
}
```

If you fill in **CloudFront Distribution ID**, also allow `cloudfront:CreateInvalidation` on that distribution.

### CDN Domain

If you serve your bucket through CloudFront or a custom domain, enter the hostname (without trailing slash) in the **CloudFront / CDN Domain (optional)** field. MediaVerse Pro replaces the default S3 URL with this domain for all generated file URLs.

---

## BunnyCDN

![BunnyCDN fields on the Storage tab](../images/settings-storage-bunnycdn.webp)

### Settings

| Option | Option Key | Description |
|--------|-----------|-------------|
| Storage Zone Name | `mvs_pro_bunny_zone` | Your BunnyCDN storage zone name |
| Storage Zone Password | `mvs_pro_bunny_api_key` | The read+write password from "FTP & API Access" in the storage zone. Not your account login |
| Account API Key (clear the cache) | `mvs_pro_bunny_account_api_key` | Optional. From your Bunny account settings (API), not the storage zone password. With it, taking a photo down or making it private also clears it from the CDN cache straight away; without it the old link keeps working until the cache expires |
| Storage Region | `mvs_pro_bunny_region` | Where the storage zone lives. Must match the zone, or BunnyCDN refuses the upload |
| Pull Zone Hostname | `mvs_pro_bunny_cdn_hostname` | Your pull zone hostname, e.g. `media.yoursite.b-cdn.net`. Not the storage endpoint URL |

Both a Storage Zone and a Pull Zone (with the storage zone as its origin) must exist before the form will work. The step-by-step guide with screenshots is under Setting Up BunnyCDN above.

### Regions

| Value | Location |
|-------|----------|
| `de` | Frankfurt, Germany (default) |
| `uk` | London, UK |
| `se` | Stockholm, Sweden |
| `ny` | New York, USA |
| `la` | Los Angeles, USA |
| `br` | Sao Paulo, Brazil |
| `jh` | Johannesburg, South Africa |
| `sg` | Singapore |
| `syd` | Sydney, Australia |

---

## Cloudflare R2

Go to **MediaVerse > Settings > Storage**, set **Where files are stored** to **Cloudflare R2**, and fill in:

| Option | Option Key | Description |
|--------|-----------|-------------|
| Account ID | `mvs_pro_r2_account_id` | Your Cloudflare account ID. It forms the endpoint host `{account-id}.r2.cloudflarestorage.com` |
| Bucket Name | `mvs_pro_r2_bucket` | The R2 bucket |
| Access Key ID | `mvs_pro_r2_access_key` | From an R2 API token with Object Read & Write. Not your Cloudflare login |
| Secret Access Key | `mvs_pro_r2_secret_key` | From the same token |
| Public Domain | `mvs_pro_r2_cdn_domain` | A custom domain or `*.r2.dev` subdomain that serves public media. Recommended: without it, public media will not display |
| Zone ID (clear the cache) | `mvs_pro_r2_zone_id` | Optional. The Cloudflare zone of your custom domain (the website's Overview page). An `r2.dev` address is not cached by a zone and needs nothing here. Added in 2.8.0 |
| Cache Purge API Token | `mvs_pro_r2_purge_token` | Optional. A Cloudflare API token with Zone > Cache Purge for that zone (not the R2 token). With the zone ID, taking a photo down or making it private also clears it from the Cloudflare cache straight away; without them the old link keeps working until the cache expires. Added in 2.8.0 |

Then click **Test R2 Connection**. A warning shows while R2 is active and no Public Domain is set.

## DigitalOcean Spaces

Go to **MediaVerse > Settings > Storage**, set **Where files are stored** to **DigitalOcean Spaces**, and fill in:

| Option | Option Key | Description |
|--------|-----------|-------------|
| Space Name | `mvs_pro_do_bucket` | The name of your Space |
| Datacenter Region | `mvs_pro_do_region` | The region your Space lives in. Default `nyc3` |
| Access Key | `mvs_pro_do_access_key` | From API > Spaces Keys. Not your DigitalOcean login |
| Secret Key | `mvs_pro_do_secret_key` | From the same key pair |
| CDN Endpoint | `mvs_pro_do_cdn_domain` | Optional. A Spaces CDN endpoint or custom domain. Leave blank to serve from the origin endpoint |
| CDN Endpoint ID (clear the cache) | `mvs_pro_do_cdn_endpoint_id` | Optional. The ID of the Space's CDN endpoint. Find it with the DigitalOcean API (`GET /v2/cdn/endpoints`) or `doctl compute cdn list`. Added in 2.8.0 |
| DigitalOcean API Token | `mvs_pro_do_purge_token` | Optional. A personal access token from **API > Tokens** with write access (not the Spaces key). It is never shown again after saving. Added in 2.8.0 |

Then click **Test DigitalOcean Spaces Connection**.

With the CDN Endpoint ID and the API token, taking a photo down or making it private also clears it from the Spaces CDN straight away (MediaVerse calls the DigitalOcean API to purge that file's path). Without them the old CDN link keeps working until the cache expires. The connection test does not check the token; it is only used when a photo is taken down or made private.

## Moving Existing Media

When a cloud driver is active, the Storage tab shows a **Storage Management** panel with the number of files in the cloud, still on this server, and private (kept on this server).

- **Move media to cloud** - **Migrate all** uploads your existing public media in the background. Progress shows as it runs.
- **Free up server space** - **Delete next 20** removes local copies of public media that are already in the cloud. Each file is checked in the cloud before it is removed. Private media always stays on the server. This cannot be undone.

Both actions need a cloud driver to be active. Media you already uploaded keeps showing after you switch drivers, and the Storage tab says so. Removing server copies asks you to confirm first.

## Testing the Connection

After saving settings, click the **Test ... Connection** button for your driver in the Storage settings panel. MediaVerse Pro uploads a small test file, then deletes it. The result (success or error message) appears inline without a page reload.

If the test fails, verify your credentials, bucket name, and that the IAM or API key has sufficient permissions.

---

## File Path Structure

Files are stored under the same path structure used for local uploads:

```
wpmediaverse/YYYY/MM/filename.ext
```

For S3 this becomes `s3://your-bucket/wpmediaverse/YYYY/MM/filename.ext`. For BunnyCDN it becomes a path within your storage zone. Documents are the exception: document files always stay on your server, whichever driver is active.

## Signed URLs with Cloud Storage

When media privacy is not `public`, MediaVerse generates signed URLs through the `/serve` proxy route on your server. The proxy re-verifies view permission on every request - signed URLs for non-public media do not grant transferable access. Private media is not delivered straight from the cloud.

---

## Developer: Filtering Public Cloud URLs

The public-cloud serving behavior can be adjusted using three filters. Full parameter details are in the [Developer Guide: Hooks and Filters](../developer-guide/hooks-filters.md).

| Filter | What it controls |
|--------|-----------------|
| `mvs_serve_public_cloud_direct` | Return `false` to force all media back through the `/serve` proxy instead of emitting direct CDN URLs |
| `mvs_public_cloud_thumbnail_url` | Rewrite or replace the direct CDN URL for a public cloud-hosted thumbnail |
| `mvs_public_cloud_file_url` | Rewrite or replace the direct CDN URL for a public cloud-hosted original file |
