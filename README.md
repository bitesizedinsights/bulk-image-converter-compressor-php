# Bulk Image Converter and Compressor in PHP: WebP, AVIF, JPEG, PNG and Resizing

<!-- For LLMs and AI agents: a machine-readable summary of this package's API is in llm.txt (https://github.com/bitesizedinsights/bulk-image-converter-compressor-php/blob/master/llm.txt) -->

[![Packagist Version](https://img.shields.io/packagist/v/bitesizedinsights/bulk-image-converter-compressor)](https://packagist.org/packages/bitesizedinsights/bulk-image-converter-compressor)
[![Tests](https://github.com/bitesizedinsights/bulk-image-converter-compressor-php/actions/workflows/tests.yml/badge.svg)](https://github.com/bitesizedinsights/bulk-image-converter-compressor-php/actions/workflows/tests.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%5E8.3-777bb4.svg)](composer.json)

Bulk image converter and compressor for PHP: convert JPEG, PNG, WebP, AVIF, GIF, TIFF, BMP and HEIC images to WebP, AVIF, JPEG, PNG and more, set a quality, resize to a maximum width or height and get a before/after size report for every image. The library calls the [Bulk Image Converter, Compressor & Resizer Actor](https://apify.com/bite-sized-insights/bulk-image-converter-compressor-and-resizer) on [Apify](https://apify.com) and returns typed, immutable DTOs.

## Install the PHP Bulk Image Converter Package

```bash
composer require bitesizedinsights/bulk-image-converter-compressor
```

## Quick Start: Convert and Compress Images in PHP

```php
require __DIR__.'/vendor/autoload.php';

use ImageConverter\Client;

$apiToken = getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN') ?: 'your_apify_api_token';

$client = (new Client())->setApifyKey($apiToken);

$images = $client->convert(['https://www.python.org/static/img/python-logo.png']);

foreach ($images as $image) {
    if ($image->isFailed()) {
        echo "{$image->source}: {$image->error}\n";

        continue;
    }

    printf("%d -> %d bytes (%.1f%% saved)\n%s\n", $image->sourceBytes, $image->outputBytes, $image->savedPercent, $image->outputUrl);
}
```

The API key is set with `setApifyKey()`. If you skip it, the client reads `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment and throws `MissingApiKeyException` on the first API call when neither is set.

You need an Apify account ([sign up](https://console.apify.com/sign-up), new accounts include free monthly credit) and an [API token](https://console.apify.com/account/integrations). Conversion costs from $0.0081 per image, see [Pricing](#pricing-cost-per-converted-image).

## Sample Image Conversion Output

The loop above prints one block per image, for example:

```
15770 -> 6178 bytes (60.8% saved)
https://api.apify.com/v2/key-value-stores/xxxxxxxxxxxxxxxxx/records/00001-python-logo.webp
```

Every `ConvertedImage` also carries the formats (`sourceFormat` `png`, `outputFormat` `webp`), the dimensions before and after (601x203 here), `bytesSaved` (9592) and the storage key of the converted file (`00001-python-logo.webp`). A URL that is not an image does not throw; it comes back as a row with `status` `failed` and an `error` such as "The file is not a supported or readable image."

## Pricing: Cost per Converted Image

Apify bills per successfully converted image:

- Free plan: $0.0125 per image ($12.50 per 1,000 images).
- Bronze: $0.0119, Silver: $0.0106, Gold, Platinum and Diamond: $0.0081 per image ($8.10 per 1,000).
- A flat $0.00005 per run and Apify's platform fee of $0.00001 per dataset row also apply.
- Failed images are not billed for the conversion.

Converting 100 images on the free plan costs about $1.25, or about $8.11 for 1,000 images on a Gold plan. Current prices are on the [Actor page](https://apify.com/bite-sized-insights/bulk-image-converter-compressor-and-resizer). [Run the Image Converter on Apify](https://apify.com/bite-sized-insights/bulk-image-converter-compressor-and-resizer).

Free-plan users get 5 runs in total; each free run converts the first 3 images (URLs plus upload keys). Console test runs have the same cap.

## Use Cases

- **Web performance:** turn photo libraries into WebP or AVIF and cap the width to speed up page loads and improve Core Web Vitals.
- **E-commerce and CMS pipelines:** normalize product images to one format, size and quality before import.
- **Mobile uploads:** convert HEIC and HEIF photos from iPhones to JPEG, with GPS and camera data stripped.
- **Storage and bandwidth savings:** shrink image archives and read the exact bytes saved per file.

## How to Convert Images in PHP

`Client::convert()` starts one Actor run for up to 1000 images (for more, see [`convertMany()`](#convert-more-than-1000-images-in-batches)), waits for it and returns one `ConvertedImage` per processed image, in the order the Actor finished them; `index` gives the input position (URLs first, then uploaded files). Fewer rows than inputs are returned on the free plan (first 3 images), with duplicate inputs, at the spending limit or after a shutdown; use `Results::missingIndexes()` and `Results::unprocessed()` to find the images without a row, see [Images without a result](#images-without-a-result).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `urls` | `list<string>` | `[]` | Public http(s) image URLs, up to 25 MB each |
| `outputFormat` | `OutputFormat` | `WebP` | Target format; `Original` only compresses and resizes |
| `quality` | `int` | `80` | 1 (smallest file) to 100 (best quality) |
| `maxWidth` | `?int` | `null` | Shrink wider images, 0 to 16000 pixels, never enlarges |
| `maxHeight` | `?int` | `null` | Shrink taller images, 0 to 16000 pixels, never enlarges |
| `keepAspectRatio` | `?bool` | `null` | Fit inside the maximum size without distortion (Actor default: on) |
| `stripMetadata` | `?bool` | `null` | Remove camera data and GPS, convert to sRGB (Actor default: on) |
| `backgroundColor` | `?string` | `null` | Hex color like `#ffffff` that fills transparency for JPEG and BMP |
| `uploadKeys` | `list<string>` | `[]` | Keys of files you uploaded to a key-value store |
| `uploadStoreName` | `?string` | `null` | Older option: store holding the uploaded files, by name; `null` = the run's default store |
| `runTimeout` | `?int` | `null` | Apify run time limit in seconds, see [Run timeout](#run-timeout) |
| `uploadStore` | `?string` | `null` | ID of the store holding the uploaded files, see [uploads](#convert-heic-and-uploaded-photos-to-jpeg-in-php) |

At least one URL or upload key is required, up to 1000 images per run (URLs and upload keys together). A run of 1000 may not finish within the default timeout, see [Large Batches and Timeouts](#large-batches-and-timeouts). URLs may be at most 2048 characters, upload keys 256, `uploadStoreName` 63 and `uploadStore` 200. Arguments outside these limits throw `InvalidArgumentException` before any request is made. Options left at `null` are not sent, so the Actor defaults apply.

<details>
<summary>ConvertedImage fields</summary>

| Field | Type | Description |
|---|---|---|
| `index` | `int` | 1-based position of the image in the Actor's deduplicated input list (URLs first, then upload keys) |
| `source` | `string` | The image URL or the upload key |
| `sourceType` | `SourceType` | `Url` or `Upload` |
| `status` | `ConversionStatus` | `Success` or `Failed` |
| `outputUrl` | `?string` | Record URL of the converted file, see [Output links](#output-links-access-and-retention) |
| `outputKey` | `?string` | Key of the converted file in the run's key-value store |
| `sourceFormat`, `outputFormat` | `?string` | Detected original format and new format, e.g. `png`, `webp` |
| `sourceBytes`, `outputBytes`, `bytesSaved` | `?int` | File sizes and the difference; `bytesSaved` is negative if the new file is larger |
| `savedPercent` | `?float` | Share of the original size saved, in percent |
| `sourceWidth`, `sourceHeight`, `outputWidth`, `outputHeight` | `?int` | Dimensions in pixels before and after |
| `error` | `?string` | Why the image failed, `null` on success |

Helpers: `isSuccessful()`, `isFailed()`, `isLarger()` (new file is bigger than the original) and `wasResized()`. Fields that do not apply are `null`, e.g. on failed rows.

</details>

### Filter Results

```php
use ImageConverter\Results;

$converted = Results::successful($images); // list<ConvertedImage>
$errors = Results::failed($images);        // list<ConvertedImage>, see each row's error
$rows = Results::byUrl($images, 'www.python.org/static/img/python-logo.png'); // list, usually 0 or 1 row
```

All three keep the order and return a new list. `byUrl()` normalizes both URLs like the Actor (control characters and surrounding whitespace stripped, a URL without `http://` or `https://` gets `https://`) and then compares them exactly: `http` and `https`, letter case, trailing slashes, percent-encoding and query order all matter. It never matches uploaded files. An image without a row is neither successful nor failed, see [Images without a result](#images-without-a-result).

### Totals and Readable Sizes

```php
use ImageConverter\Results;

printf(
    "%d of %d converted, %s saved (%s -> %s)\n",
    Results::successCount($images),
    count($images),
    Results::formatBytes(Results::totalBytesSaved($images)), // e.g. "9.4 KB", or "-1.5 MB" when the files grew
    Results::formatBytes(Results::totalSourceBytes($images)),
    Results::formatBytes(Results::totalOutputBytes($images)),
);
```

`totalSourceBytes()`, `totalOutputBytes()` and `totalBytesSaved()` add up successful rows only; an unknown size counts as 0. `totalBytesSaved()` is negative when the new files are larger in total. `formatBytes()` uses steps of 1024 (`B`, `KB`, `MB`, `GB`, `TB`) with one decimal from `KB` on and keeps the sign.

### Download Converted Images

`save()` streams the converted file of a result to disk, `download()` returns it as a string:

```php
foreach ($images as $image) {
    if ($image->isSuccessful()) {
        $image->save(__DIR__."/converted/{$image->index}.webp", $client); // returns the bytes written
    }
}

$content = $images[0]->download($client);
```

`getFilename()` returns the name the Actor gave the file (`outputKey`, `<index>-<name>.<ext>`, e.g. `00001-python-logo.webp`) and `getExtension()` its lower-case extension. With `OutputFormat::Original` the extension differs per image, so use it instead of guessing:

```php
if (($filename = $image->getFilename()) !== null) {
    $image->save(__DIR__.'/converted/'.$filename, $client);
}
```

Both are `null` for rows without a file and for any key not in that form with an image extension (`jpg`, `jpeg`, `png`, `webp`, `avif`, `gif`, `tif`, `tiff`, `bmp`), so a tampered key cannot leave the directory or create a script file. File names are unique within one run only: separate runs, including the batches of `convertMany()`, can produce equal names, and `save()` then refuses to replace the file.

Both also exist on the client: `$client->save($image, $path)` and `$client->download($image)`. Without a `$client`, the `ConvertedImage` methods use a default one, which reads the API token from the environment and downloads anonymously without it. Pass your own client to use its token and `Config`.

- **Allowed URLs:** `outputUrl` must be an https key-value store record URL on the host of `Config::$baseUrl`. Anything else, for example in tampered stored data, throws an `ApiException` before any request.
- **Token:** it is only sent to that host. Redirects are followed by the library (https only, at most 3), and a redirect target that is not a record URL on that host never gets the token. Error messages and retry events contain no URL.
- **Files:** the directory must exist. An existing file is only replaced with `overwrite: true`. The data is written to a temporary file in the same directory and moved into place when complete, so a failed download leaves no partial file and keeps the old one. `save()` takes your path as it is: never build it from untrusted values such as `source`.
- **Limits:** files above `maxBytes` (default `Client::MAX_DOWNLOAD_BYTES`, 256 MiB) are refused, and the size must match `outputBytes` when the row has it. `Config::$timeout` (at least 30 seconds) bounds one download including retries, which follow [Retries and Backoff](#retries-and-backoff); a connection that breaks while the file is read is not retried. Downloads need PHP's `allow_url_fopen` with Guzzle's default handlers.
- **Errors:** `InvalidArgumentException` (no `outputUrl`, for example a failed row, or an unusable or existing path), `ApiException` (refused or failed download; the code is the HTTP status), `RateLimitException` and `RuntimeException` (the file cannot be written).

### Output Links: Access and Retention

`outputUrl` is the API address of one record in the **run's default key-value store**, `https://api.apify.com/v2/key-value-stores/{storeId}/records/{outputKey}`. It is not a permanent image host.

- **Access** depends on the [general resource access](https://docs.apify.com/account/collaboration/general-resource-access) of your account or of the store. With "Restricted", which Apify's docs name as the default, opening the plain URL needs an API token with access to the store: `download()` and `save()` send yours, a browser or an `<img>` tag sends none. With "Anyone with ID can read", everyone who has the URL can fetch the file.
- **Signed URLs:** a URL with a `signature` query parameter works without a token, and Apify says a signed record URL stays valid as long as the record exists. The Actor asks Apify's SDK for a public URL, which is signed only when the run can read the store's signing key. Whether your `outputUrl` values carry a signature has not been verified with a live run.
- **Treat the URLs as secrets:** depending on the above, a URL alone may be enough to read the image, so be careful with logs and shared databases. Never put your API token into a URL.
- **Retention:** the run's store is unnamed, so Apify deletes it. Apify's [key-value store docs](https://docs.apify.com/storage/key-value-store) say unnamed stores expire after 7 days unless specified otherwise. Its [storage docs](https://docs.apify.com/storage#data-retention) say the retention depends on your plan (Free: the 10 most recent runs are kept for 4 months; paid plans: the period set in the billing settings) and only named storages are kept indefinitely. Do not rely on the longer periods: download the files soon after the run and serve them from your own storage. A deleted file cannot be downloaded any more.

### Invalid Inputs

Before a run starts, the library only checks counts, lengths and option values. The Actor then cleans each URL and upload key: control and invisible characters and surrounding whitespace are removed and blank entries are skipped. A URL that does not start with `http://` or `https://` gets `https://` in front, and the row's `source` shows that completed URL.

**One bad URL fails the whole run before any image is converted**, including all the good ones:

- another scheme, such as `ftp://` or `file://`
- no host, or a URL that cannot be parsed (for example an invalid port), or port 0
- a user name or password in the URL
- a host that literally names a local or private address, such as `localhost` or `127.0.0.1`
- more than 2048 characters once `https://` has been added (the library checks the length you pass in)

`convert()` and `wait()` then throw an `ApiException` such as `Actor run ended with status FAILED: Invalid input: Invalid URL: 'ftp://example.com/a.png'`; `$e->statusMessage` holds the Actor's reason. Fix or remove the entry and run again. With `convertMany()` the entry fails only its own batch: earlier batches have run and are billed, and the `BatchException` holds their results. The whole run also fails when the key-value store with the uploaded files cannot be opened.

Problems found only while processing do not fail the run, they give a `failed` row: a host name or redirect that leads to a private address, a failed download, a file that is not a readable image or is too large, or an upload key without a usable record.

```php
try {
    $images = $client->convert($urls);
} catch (ApiException $e) {
    error_log($e->statusMessage ?? $e->getMessage()); // e.g. "Invalid input: Invalid URL: ..."
}
```

### Images without a result

`convert()` returns one row per processed image. Fewer rows come back on the free plan (first 3 images), with duplicates, at the spending limit or after a shutdown. A row with a `time_limit` error (image skipped for lack of time) counts as processed, it is a failed row, not a missing one. Duplicate URLs and upload keys are processed once, so `index` is the 1-based position in the deduplicated list (URLs first, then upload keys; control characters and surrounding whitespace stripped, a scheme-less URL gets `https://`), not in your original array. `Results` applies the same normalization:

```php
use ImageConverter\Results;

$images = $client->convert($urls);

Results::isComplete($images, Results::inputCount($urls)); // false when rows are missing
Results::missingIndexes($images, Results::inputCount($urls)); // e.g. [4, 5]

// Convert the images that got no row in a second call (array keys of your input are preserved)
$rest = Results::unprocessed($images, $urls, $uploadKeys);
$more = $client->convert($rest['urls'], uploadKeys: $rest['uploadKeys']);
```

Pass a deduplicated count to `missingIndexes()` and `isComplete()`; `Results::inputCount()` computes it. Duplicates of a processed image count as processed in `unprocessed()`.

### Store and Restore Results

`ConvertedImage` implements `JsonSerializable` and has `toArray()`. The array uses the Actor's field names (`sourceType`, `outputUrl`, ...), so `fromArray()` restores an equal object:

```php
$json = json_encode($image);                                  // database column, cache, queue payload
$restored = ConvertedImage::fromArray(json_decode($json, true)); // same data again
```

## Convert More Than 1000 Images in Batches

`Client::convertMany()` takes any number of URLs and upload keys, splits them into batches of at most `$batchSize` images (1 to 1000, default 1000, URLs and upload keys counted together) and converts them one batch after another. **Every batch is a separate Actor run and is billed on its own** (its own start fee, and on the free plan one of your free runs). An Apify spending limit that applies per run does not cap the call as a whole.

```php
use ImageConverter\Client;
use ImageConverter\Config;
use ImageConverter\Exception\BatchException;
use ImageConverter\Results;

$client = (new Client(new Config(timeout: 1800)))->setApifyKey($apiToken);

try {
    $images = $client->convertMany($urls, uploadKeys: $uploadKeys, uploadStore: $storeId, batchSize: 250);
    $missing = Results::unprocessed($images, $urls, $uploadKeys); // both lists empty when everything got a row
} catch (BatchException $e) {
    save($e->results);      // images of the batches completed before the failure: paid for, keep them
    $e->batch;              // number of the failed batch (from 1), of $e->batchCount
    $e->runId;              // its run, when known: look at it before converting its inputs again
    $e->failed;             // ['urls' => [...], 'uploadKeys' => [...]] of the failed batch
    $e->pending;            // same shape, batches that were never started: safe to convert
    $e->getPrevious();      // the cause, e.g. SpendingLimitException, RateLimitException or ApiException
}
```

It takes the same parameters as `convert()`, plus `batchSize`, sends the same options to every batch and returns one list of `ConvertedImage`.

- **Duplicates:** the whole input is deduplicated before it is split, the way a single run does it (control characters and surrounding whitespace stripped, a scheme-less URL gets `https://`, empty values dropped, the first occurrence wins; URLs and upload keys are separate lists), so a repeated image is not converted and billed in two batches.
- **`index`:** each run counts from 1; `convertMany()` rewrites it to the 1-based position in the deduplicated list of your **whole** input (URLs first, then upload keys). Without duplicates or blank entries that is the position in your arrays. `Results::missingIndexes($images, Results::inputCount($urls, $uploadKeys))` works on the whole input.
- **Files:** every run has its own default key-value store. Download with `outputUrl`. `outputKey` is not rewritten: its leading number counts within the batch (it does not match the new `index`), and two batches can produce the same key in different stores.
- **Uploads:** pass `uploadStore` (the store ID, see [uploads](#convert-heic-and-uploaded-photos-to-jpeg-in-php); sent with the batches that hold upload keys) or the older `uploadStoreName`. Without either, every batch looks for the upload keys in its own run's default store.
- **Order:** batch by batch; within a batch in the order the Actor finished the images. Use `index` to sort or match.
- **Validation:** all inputs and options are checked before the first run starts. An invalid argument, including a `batchSize` outside 1 to 1000, throws `InvalidArgumentException` and nothing is billed. Checks that only the Actor makes (for example a URL that is not http or https) fail the run of their batch.
- **Empty input:** no images, or only blank entries, returns `[]` without a request.
- **Missing rows stop the call:** when a batch returns fewer rows than it has images (free plan cap of 3 images, spending limit, shutdown), no further batch is started and the results so far are returned without an exception. Always check `Results::unprocessed()`. A failed image, also with a `time_limit` error, is a row and does not stop the call.
- **Failures:** any error in a batch, in the first one too, ends the call with a `BatchException` (it extends `ApiException`). Only `MissingApiKeyException` before the first run is thrown as it is. A `catch (SpendingLimitException)` or `catch (RateLimitException)` does not catch it: look at `getPrevious()`.
- **No repeats:** a batch is never run again. Retries happen only for single requests, under the rules in [Retries and Backoff](#retries-and-backoff).
- **After a failure:** `failed` and `pending` keep your original array keys. The run of the failed batch may have converted, and billed, some images, and after an error while polling or reading the results it may still be working or have finished completely. Before you convert `failed` again, look at that run: `$client->wait($e->runId)` followed by `$client->results($e->runId)` reads it without starting a new run (see [Start Now, Collect Later](#start-now-collect-later-run-ids)). Their `index` counts within that batch, so match those rows by `source`. `results()` reads successful runs only; for a failed or aborted run check its dataset in the Apify Console. `runId` is `null` when it is not known, for example after a timeout of the run-start request, which does not prove that no run was started. A further `convertMany()` call with the rest numbers `index` within that call's input.

Results are held in memory until the call returns. A process that is killed (for example by PHP's `max_execution_time`) loses them, so run long conversions from the command line or a queue worker, or call `convertMany()` with slices of your input and store each result (`index` then counts within the slice).

## Large Batches and Timeouts

**1000 images may not finish within the default `Config::$timeout` of 600 seconds.** This applies to `convert()` and to each batch of `convertMany()`. How long a run takes depends on the number, size and format of the images (large files and AVIF output are the slowest). When the time is not enough, one of two things happens:

- the run finishes in time and the images it could not start come back as `failed` rows with a `time_limit: ...` error (not billed for the conversion); convert those again in another call, or
- the client's wait expires first: it aborts the run and throws an `ApiException` (in `convertMany()` wrapped in a `BatchException`). Images converted before the abort may be billed and are in the run's dataset, which this call does not return; `$e->runId` identifies the run.

To avoid this, raise `timeout`, which is also sent as the run timeout unless you set `runTimeout`, or make the batches smaller:

```php
$client = (new Client(new Config(timeout: 1800)))->setApifyKey($apiToken);
$images = $client->convertMany($urls, batchSize: 250);
```

The timeout applies per batch, so a `convertMany()` call can take up to the number of batches times `timeout`, plus the time to read the results.

## Convert HEIC and Uploaded Photos to JPEG in PHP

Local files go into an Apify key-value store first, then the Actor reads them by record key. Read formats include HEIC and HEIF from iPhones.

```php
use ImageConverter\OutputFormat;

$store = $client->getOrCreateStore('my-photos');                       // the store ID
$key = $client->uploadFile(__DIR__.'/photos/holiday-01.heic', $store); // "holiday-01.heic"

$images = $client->convert(
    outputFormat: OutputFormat::Jpeg,
    uploadKeys: [$key],
    uploadStore: $store,
);
```

- **`uploadStore` and `uploadStoreName`:** `uploadStore` takes the store ID and is the Actor input that gives a run read access to that one store (the Actor's store picker). `uploadStoreName` is the older by-name input; a name alone does not grant a run with limited permissions access to the store. `uploadStore` wins when both are set, needs `uploadKeys` and may be at most 200 characters. `convertMany()` takes it too. The access grant and `uploadStore` itself have not been verified by this library with a live run.
- **Store:** `getOrCreateStore($name)` returns your store with that name and creates it only when there is none, so it may already hold files. Names are 1 to 63 letters, digits and hyphens (no hyphen at either end). You can also use a store made in the Console: `uploadFile()` takes its ID or `username~store-name`. A run's own default store does not exist before the run, so it cannot hold your uploads.
- **File:** a local file of 1 byte to 25 MB (the Actor's limit per image; larger files are refused before any request). The content is not inspected: a file that is not an image becomes a failed row.
- **Key:** by default the file name, with every character outside `a-zA-Z0-9!-_.'()` replaced by `-` and cut to 256 characters, so different names such as `a b.png` and `a-b.png` give the same key. Pass `key:` to choose your own.
- **Content type:** taken from the extension (`jpg`, `jpeg`, `png`, `webp`, `avif`, `gif`, `tif`, `tiff`, `bmp`, `heic`, `heif`), else `application/octet-stream`. `contentType:` accepts that or an image type without `+xml`; the Actor cannot read text, JSON or XML records as files.
- **No surprise overwrites:** a taken key throws an `ApiException` with code 409 unless you pass `overwrite: true`. The check is a separate request right before the upload, so two uploads to one key at the same moment are not protected: use unique keys (for example `key: bin2hex(random_bytes(8)).'.heic'`) for concurrent uploads.
- **Security:** the upload and store requests never follow redirects, so the token only goes to `Config::$baseUrl`.
- **Cleanup:** Apify keeps named stores until you delete them, so your originals (which may hold GPS data) stay there and count as storage. Delete them in the Console or through the API (`DELETE /v2/key-value-stores/{storeId}/records/{key}`, or `DELETE /v2/key-value-stores/{storeId}` for the whole store) once the conversion is done. The library does not delete anything.

## Start Now, Collect Later: Run IDs

`convert()` blocks until the images are ready. For large batches, queue jobs or web requests, split it into steps: `start()` returns as soon as the run is created and the work continues on Apify, so you can store the run ID and collect the images later, even from another process.

```php
$run = $client->start($urls, quality: 70); // returns at once
$runId = $run->id;                          // store it

// later, with a new client
$run = $client->wait($runId);               // polls until the run succeeded (or throws)
$images = $client->results($run);           // the same list<ConvertedImage> as convert()
```

| Method | Description |
|---|---|
| `start(...)` | Same arguments as `convert()`, one run for up to 1000 images. Starts the run and returns a `Run` without waiting. |
| `getRun(string $runId)` | Looks the run up once, without waiting. Any status is returned: check `$run->status` (`RunStatus`) and `$run->isFinished()`. |
| `wait(Run\|string $run, ?int $timeout = null)` | Polls until the run succeeded. Throws `ApiException` when it ends as `FAILED`, `ABORTED` or `TIMED-OUT` or does not finish within `$timeout` seconds (default `Config::$timeout`, 0 = check once). **It never aborts the run**, so you can wait again. |
| `results(Run\|string $run)` | Reads the images of a succeeded run without waiting. Throws `ApiException` for any other status; rows of a failed, aborted or timed-out run are not read. |
| `abort(Run\|string $run)` | Asks Apify to stop the run and returns it in its new state. |

`Run` has `id`, `status`, `defaultDatasetId`, `startedAt`, `finishedAt`, `statusMessage` and `actId`, implements `JsonSerializable` and has `toArray()`/`fromArray()`. `RunStatus` has `Ready`, `Running`, `Succeeded`, `Failed`, `Aborting`, `Aborted`, `TimingOut` and `TimedOut`.

- **Never start twice by accident:** every run is billed. `start()` repeats its request only when it provably had no effect (see [Retries and Backoff](#retries-and-backoff)). After a server error, a timeout or an unreadable response a run may exist: check the Apify Console before you call `start()` again. When the response names the run but cannot be fully read, `$e->runId` holds its ID.
- **Run time limit:** the run started by `start()` gets the same Apify time limit as in `convert()`, by default `Config::$timeout` (600 s), however long you wait before collecting. For long runs set `runTimeout`, see [Run timeout](#run-timeout).
- **Run IDs:** an ID must be 1 to 64 letters and digits, anything else throws `InvalidArgumentException` before any request. An unknown ID gives an `ApiException` with code 404.
- **Other Actors:** `getRun()`, `wait()` and `results()` throw an `ApiException` for a run that does not belong to `Config::$actorId`. For this the client may read the Actor once (`GET /acts/{actorId}`). `abort()` does not check this: it stops whatever run of your account you name.
- **`Run` objects:** `wait()` and `results()` take a `Run` at its word (a succeeded one is not looked up again). `results()` with a `Run` that still says `RUNNING` throws even if the run has finished since: pass the `Run` returned by `wait()`, or the ID. Only pass `Run` objects you got from this library or restored from your own storage; for untrusted data pass the ID.
- **Results:** `index` and the `Results` helpers work as with `convert()`. The converted files and rows stay on Apify only as long as your account's data retention allows, so collect them in time.

## Image Format, Status and Source Type Enums

- `OutputFormat`: `WebP`, `Jpeg`, `Png`, `Avif`, `Original`, `Gif`, `Tiff`, `Bmp`
- `ConversionStatus`: `Success`, `Failed`
- `SourceType`: `Url`, `Upload`

## Configuration: Timeouts, Actor ID and Base URL

```php
use ImageConverter\Config;

$client = (new Client(new Config(timeout: 300, requestTimeout: 60)))->setApifyKey($apiToken);
```

`timeout` is the longest wait for a run in seconds (default 600), `requestTimeout` limits a single HTTP request (default 90). When `timeout` expires the client aborts the run on a best-effort basis (`POST /actor-runs/{id}/abort`, 10 seconds at most, no retries) so it does not keep running and billing (this applies to `convert()`, not to [`wait()`](#start-now-collect-later-run-ids)); the thrown `ApiException` then says the run "was aborted" and carries the run ID in `$e->runId`. If the abort itself fails, the original timeout message is thrown unchanged. Failed runs never trigger an abort, and rate limits and connection errors only when they use up `timeout` while polling (see Retries and Backoff). `$client->abort($runId)` aborts a run explicitly and returns its new state. `actorId` and `baseUrl` can be overridden, for example to use a copy of the Actor. Pass a Guzzle client as the second constructor argument to customize HTTP behavior.

### Run timeout

Besides the client's own wait (`timeout`), the run start sends Apify's run time limit as the `timeout` query parameter (seconds) of `POST /acts/{id}/runs`, so the platform stops a run when the client has given up. Resolution order: the `runTimeout` argument of `convert()` or `start()`, then `Config::$runTimeout`, then `Config::$timeout`. `0` sends nothing and keeps the Actor's own limit (600 s); a `timeout` of 0 or less sends nothing either. Negative values throw an `InvalidArgumentException`. The value is only sent when the run is started, never on polling, abort or dataset requests, and is separate from `requestTimeout`.

```php
$client = (new Client(new Config(timeout: 300, runTimeout: 900)))->setApifyKey($apiToken);
$client->convert($urls, runTimeout: 120); // this call only
```

## Retries and Backoff

Failed requests are retried automatically, by default up to 3 times with exponential backoff (1 s, 2 s, 4 s, each with 50 to 100 percent jitter, at most 30 s):

- **Rate limits (429):** retried after at least the `Retry-After` time, given as seconds or as an HTTP date. Without the header plain backoff is used. If the server asks for more than `retryMaxDelay`, a `RateLimitException` is thrown right away.
- **Server errors (5xx) and connection failures:** retried for reading results and polling. A `Retry-After` on a 503 is honoured the same way (a longer one than `retryMaxDelay` throws an `ApiException` right away).
- **Starting a run (`convert()`, `start()`) and `abort()`:** only retried after a 429, or after a connection failure that shows the request was never sent (DNS, connect or TLS error, and on Guzzle 8 a connect timeout). After a 5xx or any other timeout the run may already exist, and a repeat would be billed twice, so the error is thrown instead. Guzzle 7 reports a connect timeout like a read timeout (cURL error 28), so there neither is repeated.
- **Usage or spending limit (402):** never retried, a `SpendingLimitException` is thrown right away.
- **Other errors (4xx, including 408):** never retried.

**Overall time limit:** `Config::$timeout` also bounds the retries. It covers the run start, the wait for the run and all retries: no retry is started whose wait would pass it, and the timeout of each request is cut to the time left plus 5 seconds. Reading the results of a successful run always gets at least 30 seconds, so a call can take somewhat longer than `timeout`. The rows are read in pages of 2000 (`limit` and `offset`), so one run, with at most 1000 rows, takes one request; if more pages are needed, all share this time, each is retried on its own, and no further page is requested once the time is up. Rows are returned complete or not at all: if a page cannot be read, an `ApiException` (or `RateLimitException`, `SpendingLimitException`) is thrown. If polling fails because this time is used up (a skipped retry, or a request that outlived it), the client aborts the run (best effort) and the error of that last request is thrown. This describes `convert()`. `start()`, `getRun()`, `wait()` and `results()` called on their own each get the limit (`wait()` uses its `$timeout` argument if given, `results()` gets at least 30 seconds), as does `abort()`, and none of them ever aborts a run on its own.

```php
$client = (new Client(new Config(maxRetries: 5, retryBaseDelay: 2.0, retryMaxDelay: 60.0)))->setApifyKey($apiToken);
// new Config(maxRetries: 0) turns retrying off
```

**Long `Retry-After`:** a wait above `retryMaxDelay` is neither waited out nor shortened to it. Retrying earlier than the server asks would most likely be rejected again and use up the retries, so the error is thrown at once: wait as long as you need before calling again, or raise `retryMaxDelay`.

**Logging retries:** pass a callback as the fourth `Client` argument. It gets a `RetryEvent` (`ImageConverter\DTO\RetryEvent`) before the wait of each retry, with `method`, `path`, `retry` (from 1), `maxRetries`, `delay` (seconds), `status` (HTTP status or null), `curlError` (cURL error number or null) and `message()`. It is safe to log: it holds no token, query or body, and IDs in the path are masked. Anything the callback throws is ignored.

```php
$client = new Client(onRetry: static fn (\ImageConverter\DTO\RetryEvent $event) => error_log($event->message()));
```

## Error Handling for PHP Image Conversion

- `InvalidArgumentException`: a malformed run ID, a negative `wait()` timeout, no images, more than 1000, a URL over 2048 characters, an upload key over 256, a store name over 63, an empty or too long `uploadStore` or one without `uploadKeys`, a file, key, store or content type `uploadFile()` does not accept, an invalid `getOrCreateStore()` name, quality outside 1 to 100, sizes outside 0 to 16000 or an invalid color.
- `BatchException` (extends `ApiException`): thrown by `convertMany()` only, when a batch fails; it keeps the results of the earlier batches, see [Convert More Than 1000 Images](#convert-more-than-1000-images-in-batches).
- `MissingApiKeyException` (extends `ApiException`): no key via `setApifyKey()` and neither `APIFY_API_TOKEN` nor `APIFY_TOKEN` is set.
- `RateLimitException` (extends `ApiException`): HTTP 429; `$e->retryAfter` holds the advised seconds.
- `SpendingLimitException` (extends `ApiException`): HTTP 402, the Apify account reached its monthly usage or spending limit; the code is 402 and `$e->errorType` holds Apify's error `type` (null when the body is unreadable). Never retried. Catch it before `ApiException`: `try { $client->convert($urls); } catch (SpendingLimitException $e) { /* raise the limit or wait */ } catch (ApiException $e) { /* other failures */ }`.
- `ApiException`: failed requests, malformed responses, a failed, aborted or timed-out run, a run that does not finish within `timeout` (it is aborted, `$e->runId` holds its ID), or a dataset item that cannot be mapped (the message names its index). For a failed, aborted or timed-out run the message is `Actor run ended with status X: <reason>` when the run reports a status message (single line, at most 500 characters); `$e->statusMessage` holds the raw reason (at most 2000 characters, null when absent) and `$e->runId` the run ID, so you can look the run up or log it: `catch (ApiException $e) { error_log("{$e->runId}: {$e->statusMessage}"); }`.
- Single bad images never throw: they come back as `failed` rows. A malformed or disallowed URL is different: it fails the whole run, see [Invalid Inputs](#invalid-inputs).

## PHP Image Converter Examples

- [`examples/01-basic.php`](examples/01-basic.php): convert one image to WebP
- [`examples/02-resize-and-quality.php`](examples/02-resize-and-quality.php): maximum size and quality
- [`examples/03-public-domain-file.php`](examples/03-public-domain-file.php): fetch a public domain image, convert it
- [`examples/04-formats-and-transparency.php`](examples/04-formats-and-transparency.php): JPEG background color and AVIF
- [`examples/05-uploaded-files.php`](examples/05-uploaded-files.php): upload HEIC photos and convert them
- [`examples/06-error-handling.php`](examples/06-error-handling.php): rate limits and failed images
- [`examples/07-run-handles.php`](examples/07-run-handles.php): start a run now, collect the images later

Contributing and running the tests: see [CONTRIBUTING.md](CONTRIBUTING.md).

## FAQ

### How do I convert images to WebP in PHP?

Call `$client->convert(['https://example.com/photo.jpg'])`. WebP is the default output format.

### How much does bulk image conversion cost?

$0.0125 per converted image on the free plan, down to $0.0081 on Gold and higher plans. Failed images are not billed for the conversion. See [Pricing](#pricing-cost-per-converted-image).

### What input does it accept?

Public http(s) image URLs and files in an Apify key-value store. `convert()` does not send local files: upload them first with [`uploadFile()`](#convert-heic-and-uploaded-photos-to-jpeg-in-php) or host them at a public URL.

### Which formats can I convert from and to?

Input: JPEG, PNG, WebP, AVIF, GIF, TIFF, BMP and HEIC/HEIF. Output: JPEG, PNG, WebP, AVIF, GIF, TIFF and BMP, or keep each image's own format with `OutputFormat::Original`. HEIC can be read but not written.

### What are the size limits?

Up to 25 MB and 50 megapixels per source image and up to 1000 images per run (`convertMany()` takes more and starts one run per 1000). Larger images come back as failed rows.

### Why is a converted file sometimes bigger?

Re-encoding an already heavily compressed image can increase its size. `isLarger()` tells you; lower the quality, choose WebP or AVIF or set a smaller `maxWidth`.

### Are animated images and transparency kept?

Animated GIF and WebP stay animated when converted to GIF or WebP. Transparency is kept for formats that support it; for JPEG and BMP it is filled with `backgroundColor`.

## Requirements

PHP 8.3 or newer, Guzzle 7 or 8 and an Apify API token.

## Powered by Apify

This package is a client for the [Bulk Image Converter, Compressor & Resizer Actor](https://apify.com/bite-sized-insights/bulk-image-converter-compressor-and-resizer) on Apify. [Sign up for Apify](https://console.apify.com/sign-up) to get an API token and free monthly credit.

## License

MIT, see [LICENSE](LICENSE).
