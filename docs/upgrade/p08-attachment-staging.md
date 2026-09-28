# Attachment staging and send ownership

Apply the attachments package migrations before deploying this version. The new
forward migration adds nullable `channel_id` and `storage_driver` columns to
existing attachment tables; existing finalized rows and read responses remain
unchanged. Fresh space tables include the same columns.

Upload now returns an opaque attachment row ID in `url`. Send that ID in
`attachments[].url` together with the upload response's type and size. A send
finalizes only a validated upload from the same actor, channel, and space. The
stored name, metadata, and blob locator always come from the upload row. Sending
an arbitrary external URL or reusing another actor's token is rejected. Existing
finalized attachments remain readable, but cannot be reattached as new uploads.

PHP anonymous `Chatable` class names contain a NUL byte. Actor namespaces now
escape that byte before persistence so PostgreSQL can compare upload and send
identities. Named actor classes are unchanged. If an older SQLite deployment
has an unfinished upload from an anonymous actor class, upload that file again
before sending; the old staged token will fail closed.

Applications providing a custom storage driver for uploads must implement
`AddressableStorageDriver`: `locator(key)` must return the exact locator that
`delete(locator)` can remove, and `storeAt(file, key)` must persist at that key.
Uploads with a driver that only implements `StorageDriver` fail closed. Custom
attachment repositories can implement `FinalizesValidatedAttachments`; the
older `AttachmentStoreRepository` method remains callable but is not used for
nonempty send payloads. Uploads must run outside an enclosing database
transaction so the staging row commits before the blob write.

Schedule `php artisan chatom:attachments:sweep` regularly. It retries deletion
of unfinished `staging` and `failed` uploads after 60 minutes by default. Use
`--minutes` to change that grace period; keep it longer than the largest allowed
upload and probe duration. To reclaim validated uploads that were never sent,
pass an explicit `--validated-minutes` retention age suited to your application;
the command does not expire them by default. A failed delete leaves the row for
a later retry. Upload, finalization and sweeping lock the row before changing
its state, so a sweep cannot delete a blob while validation is completing.
