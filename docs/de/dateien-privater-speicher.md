# Dateien im privaten Speicher

Neue Dateien an Aufträgen, Kontakten, Mitarbeitern und ähnlichen Datensätzen liegen im privaten Speicher. Dateien aus der Zeit davor verschiebt nuxbe erst, wenn das für die Installation eingeschaltet ist.

## Stand ansehen

Öffnen Sie Einstellungen und dann Grundeinstellungen. Liegen noch Dateien am alten Ort, steht oben ein Hinweis mit der Anzahl. Datensätze, deren Datei fehlt, zählen mit. Sobald das Verschieben eingeschaltet ist, verschwindet der Hinweis.

## Verschieben einschalten

1. Sichern Sie den Ordner `storage/app/public`.
2. Führen Sie auf dem Server `php artisan flux:move-media-to-private-disk --enable` aus, als Benutzer der Website.
3. Prüfen Sie mit `php artisan flux:move-media-to-private-disk --dry-run`, ob noch etwas übrig ist.

Über die API lässt sich das Verschieben nur ausschalten. Welche Datei wohin ging und welche Spalte des Datensatzes sich geändert hat, steht in `storage/logs/media-move.log`.
