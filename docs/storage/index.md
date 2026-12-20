# File storage

Store files under relative keys such as `reports/weekly.csv`. Save the key in your database so you can move the files to a different handler later and keep the same application code.

## Table of Contents

- [Configure storage](#configure-storage)
- [Work with files](#work-with-files)
- [Stream large files](#stream-large-files)
- [Store uploads](#store-uploads)
- [Write a handler](#write-a-handler)

## Configure storage

Add named handlers under `Storage` in `config/app.php`. Choose directories outside the web root that only your application can modify.

```php
use Fyre\Storage\Handlers\LocalStorage;
use Fyre\Utility\Path;

return [
    'Storage' => [
        'default' => [
            'className' => LocalStorage::class,
            'path' => Path::join(dirname(__DIR__), 'storage', 'files'),
        ],
        'uploads' => [
            'className' => LocalStorage::class,
            'path' => Path::join(dirname(__DIR__), 'storage', 'uploads'),
        ],
    ],
];
```

The [`storage()` helper](../core/helpers.md) returns the shared `default` handler. Pass a name such as `storage('uploads')` to select another. `Fyre\Storage\StorageManager` builds each handler on first use. Missing configurations and invalid handler classes raise `InvalidArgumentException`.

`LocalStorage` requires a [valid local path](../utilities/paths.md#inspect-and-format). Its constructor creates the root directory if needed and resolves it to an absolute path. Writes and moves create missing subdirectories. Keys containing symbolic links are rejected.

`LocalStorage` stages each write in the destination directory and publishes the complete file by renaming it. Exclusive writes use a hard link, so the filesystem must support hard links for `overwrite: false` and uploads.

## Work with files

```php
$files = storage();
$files->write('reports/weekly.csv', "product,count\npens,42\n");

$contents = $files->read('reports/weekly.csv');
$bytes = $files->size('reports/weekly.csv');
$type = $files->mimeType('reports/weekly.csv');
$timestamp = $files->modifiedTime('reports/weekly.csv');

$files->copy('reports/weekly.csv', 'archive/week-01.csv', overwrite: false);
$files->move('reports/weekly.csv', 'reports/latest.csv');
$files->delete('reports/latest.csv');
```

- Use slash-separated relative keys. Absolute paths, backslashes, colons, control characters, empty segments, `.`, `..` and segments ending in a space or dot raise `InvalidArgumentException`.
- `exists()` returns `false` for a missing file. `delete()` ignores missing files. Reading a missing file or its metadata raises `Fyre\Storage\Exceptions\StorageException`.
- `write()`, `writeStream()`, `copy()` and `move()` replace existing files by default. Pass `overwrite: false` to fail with `StorageException` if the destination exists.
- `modifiedTime()` returns a Unix timestamp. `LocalStorage::mimeType()` uses `ext-fileinfo` to inspect the contents.
- Use [File and Folder](../utilities/file-system.md) for operations on local paths, such as listing a directory or changing permissions.

When a local move requires a copy, including with `overwrite: false`, the handler first renames the source to a temporary key. This protects any new file written to the source key during the copy. If the copy fails, the handler tries to restore the original. If it cannot do so safely, the `StorageException` message gives the key where you can recover the original.

## Stream large files

Use PSR-7 streams to transfer files between handlers without loading the entire file into memory. `writeStream()` reads from the current position and leaves the stream open. The caller closes streams returned by `readStream()`.

```php
$stream = storage()->readStream('archive/week-01.csv');

try {
    storage('uploads')->writeStream('reports/weekly.csv', $stream, overwrite: false);
} finally {
    $stream->close();
}
```

## Store uploads

Use [`UploadedFile::storeTo()`](../http/requests.md#working-with-uploaded-files) to validate an upload before writing it. The returned key includes the directory. Pass an empty string to store the file at the root.

```php
use Fyre\Http\UploadedFile;

$file = $request->getUploadedFile('profile.avatar');

if ($file instanceof UploadedFile && $file->getError() === UPLOAD_ERR_OK) {
    $key = $file->storeTo(
        storage('uploads'),
        'avatars',
        allowedTypes: ['image/jpeg' => 'jpg', 'image/png' => 'png'],
        maxSize: 5 * 1024 * 1024
    );
}
```

`storeTo()` stages the upload in the system temporary directory, enforces the byte limit and checks the contents with `ext-fileinfo`. It generates a random name and writes the validated file with `overwrite: false`. A successful call consumes the upload.

## Write a handler

Extend `Fyre\Storage\Storage` and set `className` to your class. The container passes the configuration as `$options` and can inject other constructor dependencies. If you define a constructor, pass `$options` to `parent::__construct()`.

Implement `readStream()`, `writeStream()`, `move()`, `exists()`, `delete()`, `size()`, `mimeType()` and `modifiedTime()`. Call `static::validateKey($key)` before using each key. Report failed operations with `StorageException`. Publish only complete writes and use an atomic create operation for exclusive writes. Checking `exists()` before writing leaves time for a competing writer to create the same file.

The base class implements `read()`, `write()` and `copy()` with streams. Override these methods when the handler supports a native operation with the same behavior. Implement `move()` using a native move or a way to delete only the version you copied. A separate unconditional delete can remove a concurrent replacement.

Use the [shared storage tests](../../tests/TestCase/Storage/StorageTestTrait.php) with an isolated `$storage` instance for each test. Define the expected error messages in your test class so the assertions match your handler. The [local handler tests](../../tests/TestCase/Storage/LocalStorageTest.php) show the setup and additional filesystem checks.
