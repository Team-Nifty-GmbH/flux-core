# Files in the private storage

New files on orders, contacts, employees and similar records are kept in the private storage. nuxbe moves files from before that only after moving has been switched on for the installation.

## See what is left

Open Settings, then Core Settings. While files are still in the old place, a note at the top shows how many. Records whose file is missing are counted as well. The note disappears once moving is switched on.

## Switch moving on

1. Back up the folder `storage/app/public`.
2. Run `php artisan flux:move-media-to-private-disk --enable` on the server, as the user of the website.
3. Run `php artisan flux:move-media-to-private-disk --dry-run` to check whether anything is left.

The API can only switch moving off. `storage/logs/media-move.log` lists which file went where and which column of the record changed.
