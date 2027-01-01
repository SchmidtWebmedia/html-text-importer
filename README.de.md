# HTML Text Importer für TYPO3

[English](README.md) · **Deutsch**

HTML Text Importer ist ein Entwicklungswerkzeug, das strukturierte lokale HTML-Dokumente in reguläre TYPO3-Text-Inhaltselemente (`tt_content`, `CType=text`) importiert. Die Extension eignet sich besonders für Datenschutzerklärungen, Impressum, AGB und weitere längere Dokumente mit Überschriften.

Jede ausgewählte Überschrift beginnt ein neues Inhaltselement. Die Überschrift wird in das native Feld `header` übernommen, ihre Ebene in `header_layout` und der nachfolgende Inhalt in `bodytext`. Wortlaut, Sprache, Abschnittsreihenfolge und verschachtelte Textstrukturen des Dokuments bleiben erhalten.

Die Datensätze verwenden ausschließlich Standardfelder von TYPO3. Sie lassen sich im Backend bearbeiten, exportieren und auf ein TYPO3-System übertragen, auf dem diese Extension **nicht installiert sein muss**. Die Extension benötigt keine Änderungen an der Datenbankstruktur, eigenen Inhaltselementtypen, Frontend-Plugins oder Rendering-Templates.

## Voraussetzungen

- Eine Composer-basierte TYPO3-Installation mit `typo3/cms-fluid-styled-content` und einer vorhandenen Zielseite.
- PHP ab 8.2 mit den Erweiterungen DOM, libxml und mbstring.
- Eine lokale, UTF-8-kodierte HTML-Datei.

TYPO3 12.4, 13.4 und 14.3 sind in der Kompatibilitätstestmatrix enthalten und wurden erfolgreich lokal getestet. Die geprüften Patch-Versionen finden sich im Abschnitt [Tests](#tests). Zusätzlich gelten die Systemvoraussetzungen der jeweiligen TYPO3-Version.

## Installation

Während der Entwicklung kann der lokale Checkout als Composer-Pfad-Repository im TYPO3-Projekt eingebunden werden. Passe den Pfad gegebenenfalls an die Position der Extension an.

```bash
composer config repositories.html-text-importer path ../html-text-importer
composer require schmidtwebmedia/html-text-importer:@dev
```

Für die ausschließliche Verwendung in der Entwicklungsumgebung kann die Extension als Dev-Dependency installiert werden.

```bash
composer require --dev schmidtwebmedia/html-text-importer:@dev
```

Nach einer Veröffentlichung des Pakets auf Packagist ist das Pfad-Repository optional. Die Installation erfolgt dann mit `composer require schmidtwebmedia/html-text-importer` oder `composer require --dev schmidtwebmedia/html-text-importer`.

Mit `vendor/bin/typo3 html:import --help` kannst du prüfen, ob der Befehl registriert ist. Die nachfolgenden Befehle werden im TYPO3-Projektverzeichnis ausgeführt.

## Verwendung

Dieser Aufruf analysiert eine Datenschutzerklärung für Seite 9. H2-Überschriften teilen das Dokument in einzelne Text-Inhaltselemente auf.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --section-index \
    --dry-run
```

Prüfe die erkannten Überschriften, neu anzulegenden Elemente, die zu erhaltenden Datensätze, Warnungen und eventuelle Fehler. Entferne anschließend `--dry-run`, um den Import auszuführen.

Mehrere Überschriftenebenen sowie eine andere Zielspalte oder Sprache können gemeinsam angegeben werden.

```bash
vendor/bin/typo3 html:import \
    --file=agb.html \
    --page=9 \
    --col-pos=1 \
    --language=1 \
    --split-level=h2,h3
```

Die Zielseiten-UID bezeichnet die Seite in der Standardsprache. Eine andere Sprache muss in der Site-Konfiguration für die Zielseite eingerichtet sein. Übersetzte Importe erzeugen eigenständige Inhaltselemente in der ausgewählten Sprache, die sich im freien Übersetzungsmodus bearbeiten lassen.

### Kommandozeilenreferenz

Der Befehl verwendet benannte Optionen. Für einen Import sind ausschließlich `--file` und `--page` verpflichtend. Alle übrigen Optionen sind optional.

```bash
vendor/bin/typo3 html:import --file=datenschutz.html --page=9
```

Dieser minimale Aufruf hängt sofort neue Text-Inhaltselemente in Spalte `0` in der Standardsprache (`0`) an und trennt das Dokument an H2-Überschriften. Die führende H1 wird übernommen, der Abschnittsindex ist deaktiviert. Mit `--dry-run` lässt sich jeder Modus vorab prüfen.

#### Importer-Optionen

Optionen mit einem Wert können als `--option=wert` oder `--option wert` angegeben werden. Setze Dateipfade mit Leerzeichen in Anführungszeichen. Schalter wie `--update` nehmen keinen Wert entgegen. Kommagetrennte UID-Listen enthalten positive Ganzzahlen (beispielsweise `--preserve=42,43`), wobei doppelte UIDs ignoriert werden.

| Option | Verpflichtend? | Standardwert bei Weglassen | Beschreibung |
| --- | --- | --- | --- |
| `--file=PATH` | Ja | Keiner | Pfad zu einer lesbaren, nicht leeren lokalen UTF-8-HTML-Datei oder einem Fragment. Absolute und relative Pfade sind möglich. Relative Pfade beziehen sich auf das Arbeitsverzeichnis des Befehls. Externe URLs werden nicht unterstützt. |
| `--page=UID` | Ja | Keiner | Positive UID der TYPO3-Zielseite im Live-Workspace. Auch bei fremdsprachigen Inhalten wird die UID der Seite in der Standardsprache angegeben. Der Seitentyp muss Inhaltselemente erlauben. |
| `--col-pos=INTEGER` | Nein | `0` | Zielspalte im TYPO3-Backend (`tt_content.colPos`). Verwende die im Seitenlayout konfigurierte Spaltenposition. Zuordnung, Ersetzung und Schutz bestehender Datensätze beziehen sich ausschließlich auf diese Spalte. |
| `--language=ID` | Nein | `0` | Nicht negative TYPO3-Site-Sprach-ID (`sys_language_uid`). Beispielsweise wählt `--language=1` die Sprach-ID 1, wenn diese für die Site konfiguriert ist. `0` steht für die Standardsprache. Damit wird die Datensatzsprache festgelegt. Der HTML-Text wird in seiner Originalsprache importiert. |
| `--split-level=LEVELS` | Nein | `h2` | Beginnt bei jeder Überschrift der gewählten Ebenen ein neues Text-Inhaltselement. Unterstützt sind `h1` bis `h6`, beispielsweise `--split-level=h2,h3`. Andere Überschriften bleiben in ihrer ursprünglichen Hierarchie im Bodytext. H6 beginnt ein neues Element mit einer H6-Überschrift im Bodytext. |
| `--skip-h1` | Nein | Aus | Überspringt die führende H1-Dokumentüberschrift, wenn sie vor dem übrigen Inhalt steht. Sinnvoll, wenn TYPO3 den Dokumenttitel bereits ausgibt. Nachfolgende H1-Überschriften werden gemäß den normalen Trennregeln verarbeitet. |
| `--section-index` | Nein | Aus (neue Elemente: `0`, bestehende Elemente: aktueller Wert) | Aktiviert das native Feld `sectionIndex` (`1`) bei neu erstellten Elementen und mit `--update` auch bei eindeutig zugeordneten bestehenden Textelementen. Dies gilt auch bei identischem Bodytext. Lasse die Option weg, um die bestehenden Werte beim Update zu erhalten. |
| `--update` | Nein | Aus | Ordnet bestehende native Text-Inhaltselemente über eindeutige Überschriften zu, aktualisiert geänderten Bodytext und den ausdrücklich angeforderten Abschnittsindex direkt im bestehenden Datensatz und fügt neue Abschnitte an der passenden Position ein. UIDs und übrige Einstellungen bleiben erhalten. Unveränderte Elemente werden übersprungen, fehlende Abschnitte erhalten und Konflikte blockieren den Plan. |
| `--clean` | Nein | Aus | Setzt alle vorhandenen nativen Text-Inhaltselemente im Zielbereich zurück, einschließlich Duplikaten und ausgeblendeten Elementen. Bevor die ausgewählten alten Texte gelöscht werden, wird die gesamte Quelle mit neuen UIDs erstellt. Andere Inhaltstypen und geschützte UIDs bleiben erhalten. |
| `--exclude=UIDS` | Nein | Keine | Schützt bestimmte vorhandene UIDs während `--clean`, beispielsweise `--exclude=42,43`. Erfordert `--clean` und kann mit `--preserve` kombiniert werden. Das gesamte Quelldokument wird weiterhin importiert. Ein geschütztes Element mit derselben Überschrift wie in der Quelle kann daher neben einem neu importierten Element erhalten bleiben. |
| `--replace=UIDS` | Nein | Keine | Ersetzt ausschließlich die ausdrücklich ausgewählten vorhandenen nativen Text-Inhaltselemente, beispielsweise `--replace=123,456`. Die gesamte Quelle wird mit neuen UIDs erstellt und geprüft, bevor die angegebenen alten Elemente gelöscht werden. Alle übrigen vorhandenen Datensätze bleiben erhalten. |
| `--preserve=UIDS` | Nein | Keine | Schützt vorhandene Datensätze anhand ihrer UIDs innerhalb des Zielbereichs, unabhängig vom Inhaltstyp. Mit `--update` bleiben die geschützten Elemente unverändert erhalten. Mit `--clean` werden sie vom Löschen ausgenommen. Mit `--replace` dürfen sich die geschützten und zu ersetzenden UIDs nicht überschneiden. Der Standard-Importmodus erhält bereits alle vorhandenen Elemente. |
| `--dry-run` | Nein | Aus | Analysiert und validiert die ausgewählte Operation, zeigt die geplanten Änderungen und die relevanten vorhandenen UIDs und endet ohne Änderungen an Inhaltselementen. Beim Update enthält der Dry-Run zusätzlich Statuswerte, Einfügepositionen und Konflikte. Beim Weglassen wird die gewählte Operation nach erfolgreicher Validierung ausgeführt. |

Alle ausdrücklich angegebenen Datensatz-UIDs müssen zur ausgewählten Seite, Spalte und Sprache gehören. Die Extension validiert die Quelle und die Auswahl, bevor sie Inhaltselemente verändert. `--help` und `--version` können ohne die verpflichtenden Importoptionen aufgerufen werden.

#### Importmodi und gültige Kombinationen

Der gewählte Schalter legt den Modus fest. Ohne einen Modusschalter gilt der Standardmodus (anhängender Import).

| Modus | Auswahl | Vorhandene native Textelemente | Neue native Textelemente |
| --- | --- | --- | --- |
| Anhängen (Standard) | `--update`, `--clean` und `--replace` weglassen | Alle bleiben erhalten. | Die vollständige Quelle wird bei jedem Aufruf angehängt, auch bei bereits identischen Inhalten. |
| Aktualisieren | `--update` | Zugeordnete Elemente werden bei abweichendem Bodytext oder einem ausdrücklich angeforderten Abschnittsindex direkt aktualisiert. Nicht zugeordnete und unveränderte Elemente bleiben erhalten. | Neue Abschnitte werden gemäß der Reihenfolge der Quelle anhand vorhandener Zuordnungen eingefügt. |
| Zurücksetzen (Clean) | `--clean` | Alle Textelemente im Zielbereich werden nach erfolgreichem Erstellen der neuen Elemente gelöscht, ausgenommen geschützte UIDs. | Die vollständige Quelle wird mit neuen UIDs erstellt. |
| Selektives Ersetzen | `--replace=UIDS` | Ausschließlich die aufgelisteten Textelemente werden nach erfolgreicher Erstellung gelöscht. | Die vollständige Quelle wird mit neuen UIDs erstellt. |

- Wähle höchstens eine der Optionen `--update`, `--clean` und `--replace`. Diese Modi schließen sich gegenseitig aus.
- `--preserve` ist in allen Modi verfügbar. `--exclude` gilt ausschließlich zusammen mit `--clean`. Bei gemeinsamer Angabe werden beide Listen zusammengeführt.
- Die UID-Listen von `--replace` und `--preserve` dürfen sich nicht überschneiden.
- `--dry-run` lässt sich mit jedem Modus kombinieren. `--dry-run` allein verwendet den Standardmodus. Mit `--update --dry-run` siehst du, welche vorhandenen Textelemente geändert würden.
- `--col-pos`, `--language`, `--split-level`, `--skip-h1` und `--section-index` gelten für jeden Modus.

#### Standardoptionen der TYPO3-Konsole

Diese optionalen Schalter werden von der Symfony-Console-Anwendung in TYPO3 bereitgestellt. Ihre genaue Verfügbarkeit und das Ausgabeverhalten hängen von der installierten Symfony-Version ab. `vendor/bin/typo3 html:import --help` zeigt die in deiner Installation unterstützten Schalter.

| Option | Standardwert | Beschreibung |
| --- | --- | --- |
| `-h`, `--help` | Aus | Zeigt die Hilfe zum Befehl an und beendet ihn. |
| `-V`, `--version` | Aus | Zeigt die Version der Konsolenanwendung an und beendet sie. |
| `-q`, `--quiet` | Aus | Unterdrückt die normale Konsolenausgabe. Die Fehlerausgabe hängt von der Symfony-Version ab. |
| `--silent` | Aus (sofern verfügbar) | Unterdrückt die gesamte Konsolenausgabe einschließlich Fehlern. Verfügbar in neueren Symfony-Console-Versionen. |
| `-v`, `-vv`, `-vvv`, `--verbose` | Normale Ausführlichkeit | Erhöht die Ausführlichkeit auf ausführliche, sehr ausführliche oder Debug-Ausgabe. Der Importer zeigt seinen Plan bereits bei normaler Ausführlichkeit an. |
| `--ansi`, `--no-ansi` | Automatisch | Erzwingt oder deaktiviert ANSI-Formatierungen und Farben in der Konsolenausgabe. |
| `-n`, `--no-interaction` | Aus | Deaktiviert interaktive Rückfragen. Der Importer führt die gewählte Operation nach erfolgreicher Validierung ohne interaktive Bestätigung durch. |

Mit `--dry-run` führst du eine Analyse ohne Änderungen durch. Exit-Code `0` steht für einen erfolgreichen Import, Update, Clean-Import oder Dry-Run, `1` für Ausführungsfehler, HTML-Validierungsfehler oder Update-Konflikte und `2` für ungültige Kommandozeilenoptionen oder eine ungültige Zielauswahl.

#### Pfade in der DDEV-Entwicklungsumgebung

Das Multi-Version-DDEV-Setup dieses Repositories führt `ddev 12 typo3` im Verzeichnis `/var/www/html/.Build/12` aus. Das Stammverzeichnis des Projekts ist unter `/var/www/html` eingebunden. Eine Datei unter `public/test_data/datenschutz.html` im lokalen Repository kann daher über einen absoluten Containerpfad oder relativ zum Arbeitsverzeichnis der TYPO3-Version angegeben werden.

```bash
ddev 12 typo3 html:import \
    --file=/var/www/html/public/test_data/datenschutz.html \
    --page=2 \
    --update \
    --dry-run
```

Die entsprechende relative Dateioption lautet `--file=../../public/test_data/datenschutz.html`. Für die versionsspezifischen Befehle `ddev 13 typo3` und `ddev 14 typo3` verwendest du die entsprechende installierte TYPO3-Version.

### Vorhandene Texte nicht-destruktiv aktualisieren

Verwende `--update`, um ein überarbeitetes HTML-Dokument mit Text-Inhaltselementen abzugleichen, die bereits in TYPO3 importiert oder angelegt wurden. Prüfe die geplanten Änderungen zunächst mit denselben Einstellungen für Seite, Spalte, Sprache und Überschriftenaufteilung wie beim ursprünglichen Import.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --update \
    --dry-run
```

Entferne `--dry-run`, um den Plan auszuführen. Mit `--preserve=42,43` schützt du bestimmte Textelemente vor Änderungen. `--replace` und `--clean` sind mit `--update` nicht kombinierbar.

#### Zuordnung und Erhalt bestehender Elemente

Die Extension ordnet native Datensätze mit `CType=text` innerhalb der ausgewählten Seite, Spalte und Sprache anhand eindeutiger Überschriftentexte zu. Leerraum in Überschriften wird für die Zuordnung normalisiert. Groß- und Kleinschreibung, Satzzeichen und Nummerierung sind relevant. Eine führende Überschrift im Bodytext (beispielsweise eine importierte H1 oder H6) kann ein Element ohne nativen Header identifizieren. Eine Einleitung ohne identifizierbare Überschrift ist nur bei identischem normalisiertem Bodytext eindeutig zuzuordnen. Dadurch lassen sich früher importierte Texte mit formatierendem Leerraum im Quellcode erkennen und unter Erhalt ihrer UID normalisieren. Ändert sich der Inhalt oder die Struktur und lässt sich ein vorhandenes Element ohne Überschrift nicht sicher zuordnen, meldet der Plan einen Konflikt.

Zugeordnete Textelemente behalten ihre UID, den nativen Header, das Header-Layout, die Sichtbarkeit, den Frame und andere individuelle Einstellungen. Die Extension übergibt nur geänderte Felder an den DataHandler. Zusätzlich zu abweichendem bereinigtem `bodytext` aktiviert ein ausdrücklich angegebenes `--section-index` das Feld `sectionIndex` bei zugeordneten bestehenden Textelementen. Dies gilt auch bei identischem Bodytext. Ohne diesen Schalter werden die vorhandenen Abschnittsindex-Einstellungen beim Update erhalten. Neu eingefügte Elemente erhalten den gewählten Wert. TYPO3 pflegt seine üblichen Änderungs- und Lokalisierungsmetadaten. Sind der normalisierte Bodytext und alle angeforderten Werte bereits gespeichert, wird das Element übersprungen. Der wiederholte Import desselben Dokuments mit denselben Optionen ist damit idempotent. Geschützte Elemente und Abschnitte, die in der Quelle fehlen, behalten ihre Abschnittsindex-Einstellungen.

Alle bestehenden Abschnitte bleiben in TYPO3 erhalten, auch wenn sie in der Quelle fehlen. Andere Inhaltstypen und mit `--preserve` ausgewählte Datensätze sind geschützt. Geänderte Textelemente mit verbundenen Übersetzungen oder offenen Workspace-Versionen werden zur manuellen Prüfung als Konflikt gemeldet, da der DataHandler verknüpfte Datensätze synchronisieren kann.

#### Einfügereihenfolge

Neue Abschnitte werden unmittelbar hinter dem vorhergehenden eindeutig zugeordneten Abschnitt eingefügt. Mehrere aufeinanderfolgende neue Abschnitte erscheinen in der Reihenfolge der HTML-Quelle. Am Anfang des Dokuments werden neue Abschnitte unmittelbar vor der ersten nachfolgenden Zuordnung eingefügt. Ein leerer Zielbereich der gewählten Spalte und Sprache kann am Seitenanfang initialisiert werden. Bei einem bereits befüllten Zielbereich ohne eindeutige Positionsreferenz wird ein Konflikt gemeldet.

Bestehende Inhaltselemente behalten ihre relative Reihenfolge. Der TYPO3 DataHandler kann native Sortierwerte anpassen, um Platz für neue Elemente zu schaffen. Beispielsweise ergibt ein Update mit den neuen Abschnitten Cookies und Analyse die folgende Reihenfolge.

| Bestehende Reihenfolge | Aktualisierte Quelle | Geplante TYPO3-Reihenfolge |
| --- | --- | --- |
| Allgemeine Informationen | Allgemeine Informationen | Allgemeine Informationen |
| Hosting | Hosting (geändert) | Hosting (bestehende UID) |
| Kontaktformular | Cookies | Cookies (neue UID) |
| Matomo Opt-out | Kontaktformular | Kontaktformular |
| Betroffenenrechte | Analyse | Analyse (neue UID) |
| | Betroffenenrechte | Matomo Opt-out |
| | | Betroffenenrechte |

Doppelte Überschriften in der Quelle, mehrdeutige vorhandene Überschriften, widersprüchliche Reihenfolgen oder uneindeutige Einfügepositionen führen zu einem Konflikt. Der gesamte Update-Plan wird blockiert, bis die Konflikte aufgelöst sind. Bestehende Abschnitte mit geändertem Überschriftentext werden als eigene Identitäten behandelt. Die bisherigen Abschnitte bleiben auf der Seite erhalten.

#### Importbericht

| Status | Bedeutung |
| --- | --- |
| `UNCHANGED` | Eindeutige Zuordnung mit identischem Bodytext und bereits angewendeten angeforderten Einstellungen. |
| `UPDATED` | Eindeutige Zuordnung mit abweichendem Bodytext oder einer Änderung des ausdrücklich angeforderten Abschnittsindex. Die bestehende UID bleibt erhalten. Der Bericht zeigt die geänderten Felder. |
| `INSERTED` | Neuer Quellabschnitt mit ermittelter Einfügeposition. |
| `NOT_IN_SOURCE` | Vorhandener Textabschnitt, dessen Identität in der Quelle fehlt. Er bleibt in TYPO3 erhalten. |
| `PRESERVED` | Anderer Inhaltstyp oder ausdrücklich geschützter Datensatz. |
| `CONFLICT` | Eine Zuordnung, Datensatzänderung oder Einfügung lässt sich nicht sicher ausführen. |

Der Dry-Run zeigt geplante Statuswerte, bestehende UIDs und Einfügepositionen einschließlich Verweisen auf vorangehende geplante Abschnitte. Enthält der Plan Konflikte, wird er mit einem Fehler beendet, bevor Inhaltselemente verändert werden. Der Update-Modus enthält keine Löschoperation. Schlägt eine DataHandler-Operation bei der Ausführung fehl, stoppt der Befehl und meldet die bereits eingefügten oder aktualisierten UIDs. Ein erneuter Dry-Run zeigt den verbleibenden Stand vor dem nächsten Versuch.

### Textinhalte mit einem Clean-Import zurücksetzen

Verwende `--clean`, um die Textinhalte der ausgewählten Seite, Spalte und Sprache ausdrücklich zurückzusetzen. Dies ist insbesondere nach wiederholten Importen oder für den vollständigen Austausch eines bisherigen Dokuments sinnvoll.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --clean \
    --exclude=42,43 \
    --dry-run
```

Der Dry-Run listet alle nativen Textdatensätze (`CType=text`) im Zielbereich auf, die ersetzt werden sollen, einschließlich ausgeblendeter Elemente und doppelter Überschriften. Inhaltselemente anderer Typen sowie Datensätze auf anderen Seiten, in anderen Spalten oder Sprachen bleiben erhalten. `--exclude` und `--preserve` können kombiniert werden, um bestimmte Datensätze über UIDs zu schützen. Jede geschützte UID muss zum Zielbereich gehören. Die vollständige Quelle wird importiert, einschließlich Überschriften, die bereits bei geschützten Datensätzen vorhanden sind.

Prüfe den Dry-Run, bevor du `--dry-run` entfernst. Der Befehl erstellt und verifiziert zuerst das gesamte neue Dokument und löscht anschließend die ausgewählten alten Textelemente über den DataHandler. Die Ersatztexte erhalten neue UIDs. Schlägt die Erstellung der neuen Datensätze fehl, bleiben die ursprünglichen Datensätze erhalten. Verbundene Übersetzungen und offene Workspace-Versionen der ausgewählten Datensätze erfordern eine Prüfung vor dem Clean-Import.

`--clean` schließt `--update` und `--replace` aus. Für das Zurücksetzen mit anschließendem Neuimport ist eine lesbare HTML-Datei erforderlich.

### Vorhandene Texte selektiv und sicher ersetzen

Der Standardimport hängt die Inhalte in der Reihenfolge des Dokuments in der Zielspalte an. Bestehende Elemente bleiben standardmäßig erhalten. Um bestimmte alte Textelemente zu ersetzen, ermittle ihre UIDs im TYPO3-Backend und prüfe die geplante Operation. Im Beispiel werden die Texte mit den UIDs 123 und 456 ersetzt, während ein Matomo-Opt-out mit der UID 42 erhalten bleibt.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --skip-h1 \
    --section-index \
    --replace=123,456 \
    --preserve=42 \
    --dry-run
```

Nach der Prüfung kann derselbe Befehl ohne `--dry-run` ausgeführt werden. Alle ausgewählten Datensätze müssen auf der Zielseite vorhanden sein und zur gewählten Spalte und Sprache gehören. Ersetzt werden ausschließlich Datensätze des Typs `CType=text`. Widersprüchliche Auswahlen, verbundene Übersetzungen und offene Workspace-Versionen führen zur Ablehnung der Ersetzung.

Der Befehl erstellt und verifiziert alle neuen Datensätze, bevor er alte löscht. Neue Elemente werden in Quellreihenfolge angehängt. Die ursprünglichen UIDs werden durch neue UIDs ersetzt. Prüfe daher vorhandene Links zu den alten Inhaltselementen und passe bei Bedarf die Position anderer Elemente im Backend an.

DataHandler-Operationen können unabhängig voneinander gespeichert werden. Schlägt eine Operation fehl, stoppt der Befehl weitere Operationen und meldet die bereits erstellten und gelöschten UIDs. Prüfe das Backend und die TYPO3-Logs, bevor du den Import erneut ausführst. Bei einem Teilfehler können erfolgreich erstellte Elemente neben den ursprünglichen Texten vorhanden sein. Verwende eine lokale Entwicklungskopie, bevor du die resultierenden Datensätze überträgst.

## Unterstützte HTML-Strukturen

Es werden sowohl vollständige HTML-Dokumente als auch Fragmente akzeptiert. Bei vollständigen Dokumenten wird der sichtbare Body importiert. Der Dokumentkopf enthält Metadaten.

- Überschriften `h1` bis `h6`
- Absätze, Zeilenumbrüche und horizontale Trennlinien (`p`, `br`, `hr`)
- Inline-Formatierungen (`strong`, `b`, `em`, `i`, `sub`, `sup`)
- Geordnete und ungeordnete Listen (`ol`, `ul`, `li`), auch verschachtelt
- Definitionslisten (`dl`, `dt`, `dd`)
- Hyperlinks und Anker (`a`)
- Blockzitate (`blockquote`)
- Tabellen (`table`, `caption`, `thead`, `tbody`, `tfoot`, `tr`, `th`, `td`), einschließlich übergreifender Spalten und Zeilen
- Neutrale Wrapper (`div`, `span`) und gebräuchliche Struktur-Wrapper (`main`, `article`, `section`, `header`, `footer`)

Text vor der ersten maßgeblichen Überschrift wird als Textelement ohne nativen Header importiert. Nicht ausgewählte Überschriften behalten ihre ursprüngliche Ebene im Bodytext. H6 kann einen Abschnitt beginnen, wird aber als H6-Überschrift im Bodytext gespeichert, da die Standard-Header-Layouts von TYPO3 nur H1 bis H5 abdecken.

Das folgende Fragment erzeugt beispielsweise mit `--skip-h1 --split-level=h2` zwei Inhaltselemente.

```html
<h1>Datenschutzerklärung</h1>
<h2>1. Überblick</h2>
<p>Allgemeine Informationen.</p>
<h3>Datenerfassung</h3>
<p>Weitere Informationen.</p>
<h2>2. Hosting</h2>
<ul><li>Erster Punkt</li><li>Zweiter Punkt</li></ul>
```

Das erste Element hat `header=1. Überblick`, `header_layout=2` und enthält im Bodytext den Absatz, die H3-Überschrift und den zweiten Absatz. Das zweite hat `header=2. Hosting`, `header_layout=2` und die Liste im Bodytext.

### HTML-Normalisierung für die TYPO3-Ausgabe

Vor dem Speichern des Bodytexts normalisiert die Extension den formatierenden Leerraum im HTML-Quellcode. Dadurch kann die RTE-Frontend-Verarbeitung von TYPO3 vollständige HTML-Blöcke verarbeiten. Gewöhnlicher HTML-Leerraum innerhalb von Texten wird auf ein einzelnes Leerzeichen reduziert, wenn ein Wortabstand erforderlich ist. Vollständige Absätze und Überschriften stehen jeweils auf einer Quellcodezeile. Zwischen Blöcken wird an den von TYPO3 erwarteten Stellen ein einzelner Zeilenumbruch verwendet. Explizite `<br>`-Tags, aufeinanderfolgende Zeilenumbrüche, beabsichtigte leere Absätze, geschützte Leerzeichen, Inline-Formatierungen, Listen und Tabellen bleiben erhalten.

Die folgende Adresse kann beispielsweise aus einer formatierten Quelldatei importiert werden.

```html
<p>Max Mustermann<br />
    Musterstraße 2<br />
    12345 Musterstadt</p>
```

Im Bodytext wird sie folgendermaßen gespeichert.

```html
<p>Max Mustermann<br>Musterstraße 2<br>12345 Musterstadt</p>
```

Jeder explizite HTML-Zeilenumbruch bleibt sichtbar. Die zusätzlichen Zeilenumbrüche und Einrückungen zur Formatierung des Quellcodes werden normalisiert, damit TYPO3s zeilenbasiertes `lib.parseFunc_RTE` daraus keine zusätzlichen Absätze erzeugt. Mit `--update` kann die Normalisierung auf bereits importierte, eindeutig zuordenbare Abschnitte angewendet werden, wobei deren UIDs erhalten bleiben.

### Bereinigung und Einschränkungen

Der Parser verwendet PHP DOM und XPath bei deaktiviertem Netzwerkzugriff. Sichere Links bleiben erhalten, einschließlich relativer URLs, Fragmenten und der URL-Schemata HTTP, HTTPS, mailto und tel. Eingebettete Skripte, Stylesheets, Inline-Event-Handler, Inline-Stile und individuelle CSS-Klassen werden entfernt und gemeldet. Bei Links mit unsicheren URLs wird das Linkziel entfernt und der Linktext bleibt erhalten. Externe Ressourcen werden niemals abgerufen.

Inhaltstragende Elemente außerhalb der unterstützten Liste, beispielsweise Bilder, Audio- und Videoelemente, Iframes, Formulare oder unbekannte Tags, führen zum Abbruch, bevor Datensätze verändert werden. Komplexe geometrische Layouts und projektspezifische Content Blocks liegen außerhalb des Textimports. Prüfe die Warnungen des HTML-Parsers, wenn fehlerhaftes Markup korrigiert wurde.

Native Header-Felder enthalten reinen Text mit maximal 255 Zeichen. Inline-Formatierungen in übernommenen Überschriften werden zu reinem Text. Überschriften mit Links, tiefgestelltem oder hochgestelltem Text, deren Semantik beim Übernehmen in den Header verloren ginge, werden als Fehler gemeldet. Trennüberschriften innerhalb von Listen, Tabellen oder ähnlichen Strukturen werden abgelehnt, wenn die Aufteilung ihre Struktur beschädigen würde. Fragment-IDs übernommener Überschriften bleiben als Anker am Anfang des jeweiligen Bodytexts erhalten. Projektspezifisches Frontend-Rendering und spätere RTE-Bearbeitungen können die Anzeige der Inhalte oder ihrer Anker beeinflussen. Prüfe daher das Ergebnis auf der Zielwebsite.

## Beispiel mit eRecht24

Speichere die HTML-Ausgabe deines Rechtstextes aus eRecht24 in einer lokalen UTF-8-Datei, beispielsweise `datenschutz.html`. Für andere HTML-Anbieter gilt derselbe Ablauf.

```bash
vendor/bin/typo3 html:import \
    --file=datenschutz.html \
    --page=9 \
    --split-level=h2 \
    --skip-h1 \
    --section-index \
    --dry-run
```

Prüfe vor der Verwendung von `--skip-h1`, ob die Seite bereits den Dokumenttitel ausgibt. Kontrolliere den Dry-Run und führe den Import ohne `--dry-run` aus. Enthält das Dokument ein Anbieter-Widget oder eine Opt-out-Funktion, kannst du ein vorhandenes entsprechendes TYPO3-Inhaltselement mit `--preserve` schützen und nicht unterstütztes Markup separat prüfen.

## Export und Import mit EXT:impexp

Installiere die Standard-TYPO3-Erweiterung Import / Export auf beiden Systemen (`composer require typo3/cms-impexp`). Prüfe nach dem HTML-Import die neuen Textelemente im lokalen Backend und exportiere ausschließlich die gewünschten Inhalts-UIDs. Wenn der Importer beispielsweise die neuen UIDs 201 und 202 meldet, kannst du mit dem Standard-TYPO3-Konsolenbefehl eine XML-Datei erstellen.

```bash
vendor/bin/typo3 impexp:export --type=xml \
    --record=tt_content:201 --record=tt_content:202 privacy
```

Übertrage die vom Befehl gemeldete Exportdatei auf das Zielsystem. Verwende die UID der bestehenden Zielseite (25 in diesem Beispiel).

```bash
vendor/bin/typo3 impexp:import /path/to/privacy.xml 25
```

Alternativ steht das Import-/Export-Modul im TYPO3-Backend zur Verfügung. Prüfe vor dem Import die Vorschau sowie die Zuordnung von Seiten, Spalten und Sprachen im Zielsystem. Die verfügbaren Optionen sind in der [EXT:impexp-Dokumentation](https://docs.typo3.org/c/typo3/cms-impexp/14.3/en-us/Usage/CommandLine.html) beschrieben.

Die exportierten nativen Text-Inhaltselemente haben keine Abhängigkeit von HTML Text Importer. Das Produktivsystem benötigt lediglich seine reguläre TYPO3-Rendering-Konfiguration für Inhaltselemente.

## Tests

Die Unit-Tests prüfen den HTML-Parser und den Update-Planer unabhängig von TYPO3. Die Functional-Tests verwenden das TYPO3 Testing Framework mit einer isolierten SQLite-Datenbank und prüfen alle Importmodi, den nativen Konsolenbefehl sowie den DataHandler.

```bash
composer update
vendor/bin/phpunit -c phpunit.xml
TYPO3_PATH_ROOT="$PWD/public" vendor/bin/phpunit -c phpunit.functional.xml
```

Der GitHub-Actions-Workflow führt folgende Testmatrix mit jeweils kompatiblen PHPUnit- und Testing-Framework-Versionen aus.

| TYPO3 | PHP | Testing Framework | PHPUnit |
| --- | --- | --- | --- |
| 12.4 | 8.2 | 8.x | 10.5 |
| 13.4 | 8.3 | 9.x | 11.5 |
| 14.3 | 8.4 | 9.x | 11.5 |

Die vollständige Testsuite war lokal in DDEV mit TYPO3 **12.4.45** (PHP 8.2.36), **13.4.42** (PHP 8.3.37) und **14.3.14** (PHP 8.4.28) erfolgreich. Pro Lauf wurden 27 Unit-Tests und 38 Functional-Tests mit insgesamt 377 Assertions durchgeführt, einschließlich Update- und Clean-Modus. Der GitHub-Actions-Workflow führt dieselben Tests bei zukünftigen Pushes und Pull Requests aus.

Die öffentlich verfügbare TYPO3-Version 12.4 hat das Ende ihres regulären Supportzeitraums erreicht und Composer meldet Sicherheitswarnungen für die verfügbaren Pakete. Der isolierte v12-Kompatibilitätsjob erlaubt die Installation für Tests mit synthetischen Daten. Verwende für tatsächliche Websites eine aktuelle, sicherheitsgepflegte TYPO3-Version oder geeigneten Extended Support. In der Composer-Konfiguration der Extension bleibt die reguläre Blockierung unsicherer Pakete aktiv.

## Lizenz

GPL-2.0-or-later. Siehe [LICENSE](LICENSE).
