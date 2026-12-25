# Leiterrunde: Schulungen

**Wer ist einsatzbereit, und was läuft bald ab?** Diese Nextcloud-App verwaltet Erste Hilfe, Präventionsschulungen, Führungszeugnisse und alle anderen Nachweise eurer Leiterrunde.

*English: training records and certificates for a youth leader team in Nextcloud. The interface is available in German and English.*

[Im Nextcloud App Store](https://apps.nextcloud.com/apps/leiterrunde_schulungen) · [Alle Versionen](https://github.com/ollimaz/leiterrunde_schulungen/releases) · [Änderungen](CHANGELOG.de.md) · [Fehler melden](https://github.com/ollimaz/leiterrunde_schulungen/issues)

![Schulungsstand aller Personen auf einen Blick](.github/screenshots/uebersicht.png)

## Was die App kann

- **Schulungsstand:** Für jede Person steht da, was gültig ist, was bald abläuft und was fehlt.
- **Nachweise einreichen:** Jede Person lädt ihre Bescheinigungen selbst hoch. Zuständige prüfen und genehmigen sie.
- **Eigene Schulungsarten:** Ihr legt fest, wie lange ein Nachweis gilt, ob er Pflicht ist und welche Angaben nötig sind.
- **Führungszeugnisse geschützt:** Wer Nachweise sehen, bearbeiten und genehmigen darf, stellt ihr für jede Schulungsart einzeln ein.
- **Gruppenschulungen:** eine Schulung eintragen, und alle Teilnehmenden bekommen ihren Nachweis.
- **Erinnerungen:** Nextcloud meldet sich, bevor etwas abläuft.
- **Prüfung für Veranstaltungen:** Die App Veranstaltungen zeigt beim Team, wer einsatzbereit ist.

![Nachweise prüfen und genehmigen](.github/screenshots/nachweise.png)

![Schulungsarten mit Gültigkeit](.github/screenshots/schulungsarten.png)

## Die Apps der Leiterrunde

| App | Wofür |
|---|---|
| [Leiterrunde](https://github.com/ollimaz/leiterrunde) | Personen, Rollen und Rechte, Dokumente. Grundlage für alle anderen Apps |
| [Veranstaltungen](https://github.com/ollimaz/leiterrunde_veranstaltungen) | Freizeiten und Aktionen mit Anmeldungen, Familien, Nachrichten und Kiosk |
| [Finanzen](https://github.com/ollimaz/leiterrunde_finanzen) | Auslagen, Zahlungseingänge, Bankkonten |
| [Schulungen](https://github.com/ollimaz/leiterrunde_schulungen) | Nachweise, Führungszeugnisse, Erinnerungen |
| [Messdienerplan](https://github.com/ollimaz/leiterrunde_messdienerplan) | Dienstplan mit Abfrage und automatischer Einteilung |
| [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung) | WordPress-Plugin: Anmeldung auf eurer Website |

## Installation

Ihr braucht Nextcloud 29 bis 36 und zuerst die App [Leiterrunde](https://github.com/ollimaz/leiterrunde).

1. In Nextcloud als Administrator „Apps“ öffnen und nach „Leiterrunde“ suchen.
2. Zuerst „Leiterrunde“ installieren, dann „Schulungen“.
3. Rechte prüfen: Verwaltungseinstellungen, „Leiterrunde“, „Rollen & Berechtigungen“.
4. In der App unter „Einstellungen“ die Schulungsarten anlegen und festlegen, wer sie sehen und genehmigen darf.

## For developers

This part is in English, like the source code.

### Install from source

```bash
cd /path/to/nextcloud/apps
git clone https://github.com/ollimaz/leiterrunde.git
git clone https://github.com/ollimaz/leiterrunde_schulungen.git
occ app:enable leiterrunde
occ app:enable leiterrunde_schulungen
```

### Details

- **Training types** — configurable training types with validity rules, hour requirements, type hierarchy, required flags, and per-type access control. Viewer, editor, and approver users/groups can be configured independently; empty lists grant no cross-person access, while people can always see and correct their own pending records. Editors and approvers implicitly receive the view access needed for their work. Types can also disable self-service submissions and configure their record form: file upload, title, organisation, hours, and notes can each be hidden, optional, or required. Required non-file fields are enforced when records are created or saved; required files may be uploaded later and are enforced before approval. The same form rules apply to self-service and editor workflows.
- **Training records** — per-person records with file attachments (stored via the core document storage), approval/rejection workflow, reopening of decided records for another review, per-record validity overrides for editors, and status overview
- **Certificates of conduct (FZ)** — managed as a training type instead of a separate subsystem. Existing FZ entries are migrated to approved records of the migrated “Führungszeugnis” type, preserving notes and their 36/60-month validity as per-record overrides. Its viewer/editor/approver lists are empty after migration until configured in the training-types administration view.
- **Supervisor check** — `betreuerCheck` shows at a glance whether a person may supervise
- **Rules** — configurable validity/expiry rules in the admin settings
- **Reminders** — `TrainingCheckJob` background job notifies about expiring trainings and certificates; notifications go to users/groups authorized for the affected type, not to broad legacy roles
- **Dashboard widget** — personal training status on the Nextcloud dashboard

### API

Base path `/apps/leiterrunde_schulungen/api` — authentication as in the core
app (session + `requesttoken`, or HTTP Basic + `OCS-APIRequest: true`).

| Verb | Paths |
|---|---|
| GET | `/training-types`, `/training-types/approver-options`, `/training/status`, `/training/check`, `/persons/{id}/training-status`, `/training-sessions`, `/training-sessions/{id}`, `/training-records`, `/training-records/{id}`, `/training-records/{id}/file`, `/organisations`, `/settings` |
| POST | `/training-types`, `/training-sessions`, `/training-records`, `/training-records/{id}/approve`, `/training-records/{id}/reject`, `/training-records/{id}/reopen`, `/training-records/{id}/file`, `/organisations` |
| PUT | `/training-types/{id}`, `/training-records/{id}`, `/organisations/{id}`, `/settings` |
| DELETE | `/training-types/{id}`, `/training-records/{id}`, `/training-records/{id}/file`, `/organisations/{id}` |

### Localization

Source strings are English; the maintained translation is German (informal
"du"). Only `l10n/de.json` is maintained — the generated `de.js`,
`de_DE.json` and `de_DE.js` are built with
[`l10n-tools`](https://github.com/ollimaz/leiterrunde/tree/main/l10n-tools)
from the core app.

### Development

```bash
node --check js/main.mjs
node --test tests/frontend.mjs
# in the Nextcloud Docker dev environment:
docker compose exec -T nextcloud phpunit -c /var/www/html/apps-extra/leiterrunde_schulungen/tests/phpunit.xml
```

## Lizenz

[AGPL-3.0-or-later](LICENSE)
