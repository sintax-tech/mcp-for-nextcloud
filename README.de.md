<div align="center">

# MCP for Cloud

**Eine native Nextcloud-App, die dein Nextcloud zu einem MCP-Server macht.**
Claude und andere MCP-Clients arbeiten mit deinen Dateien, Notizen, Kalendern, Kontakten, Aufgaben sowie mit Deck, Talk, Mail, Tables, Forms, Polls und Collectives, jeweils mit den eigenen Rechten der Person, und nichts verlässt den Server, was die Administration nicht erlaubt hat.

[![Tests](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml/badge.svg)](https://github.com/sintax-tech/mcp-for-nextcloud/actions/workflows/tests.yml)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34--35-0082c9?logo=nextcloud&logoColor=white)](https://nextcloud.com)
[![Nextcloud-App-Store](https://img.shields.io/badge/App%20Store-mcp-0082c9?logo=nextcloud&logoColor=white)](https://apps.nextcloud.com/apps/mcp)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4?logo=php&logoColor=white)](https://www.php.net)
[![MCP](https://img.shields.io/badge/MCP-2025--06--18%20%7C%202026--07--28-111)](https://modelcontextprotocol.io)
[![Lizenz: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue)](#lizenz)
[![XERJ Corpus Hub contributor](https://hub.xerj.org/contributors/jhowjaw/badge.svg)](https://hub.xerj.org/contributors/jhowjaw)

[English](README.md) · [Português (Brasil)](README.pt-BR.md) · Deutsch · [Español](README.es.md)

</div>

---

## Inhalt

- [Neu in 1.6.0](#neu-in-160) · [Warum](#warum) · [Funktionen](#funktionen)
- [Voraussetzungen](#voraussetzungen) · [Installation](#installation) · [Client verbinden](#client-verbinden)
- [Sicherheit](#sicherheit) · [Entwicklung](#entwicklung)
- [Änderungsprotokoll](#änderungsprotokoll) · [Lizenz](#lizenz) · [Danksagungen](#danksagungen)

## ✨ Neu in 1.6.0

- **Dateien:** `files_hash` liefert MD5 und SHA-256, das Lesen umfasst ODS-, XLSX- und PPTX-Text, Chat-Anhänge lassen sich als Dateien speichern.
- **Office-Bearbeitung:** Text in DOCX/PPTX ersetzen und XLSX-Zellen in Nextcloud setzen mit `files_replace`.
- **Aufgaben:** Erinnerungen relativ zu Fälligkeit oder Start oder zu einer festen Zeit.
- **Kalender:** Personen ohne Konto per E-Mail einladen (`calendar.external_guests`).
- **Deck:** Karten klonen und die Kartenfarbe lesen.
- **Mail und Benachrichtigungen:** Benachrichtigung an dich selbst senden; Mail-Tags auflisten, suchen und setzen.
- **Berechtigungen:** neue Stufenstruktur für Dateien, Kalender und Mail mit einmaliger Migration und Prüfhinweis für Admins.

[Vollständige Änderungen](CHANGELOG.md) · Frühere Versionen: [Historie](HISTORY.de.md)

## 🎯 Warum

KI-Assistenten nützen am meisten, wenn sie die Werkzeuge erreichen, die ein Team schon benutzt. Sie an Nextcloud anzuschließen bedeutet sonst Skripte mit gemeinsamen Passwörtern, weite API-Tokens oder Daten, die woandershin kopiert werden. **MCP for Cloud** läuft **in** deinem Nextcloud:

- **Eine URL pro Instanz.** `https://cloud.example.com/apps/mcp/`. Keine Subdomain, kein zusätzlicher Dienst, kein Node/Docker/AppAPI.
- **Anmeldung mit Nextcloud.** Clients wie claude.ai nutzen OAuth („Anmelden“): die Person meldet sich im eigenen Nextcloud an und klickt **Erlauben**. App-Passwörter (HTTP Basic) funktionieren weiter für andere Clients.
- **Die Administration behält die Kontrolle.** Schalter für den Dienst, Berechtigung pro Benutzer, **Matrix Benutzer × Berechtigung** und **Gruppenberechtigungen nativer Nextcloud-Gruppen**. Lesen ist für berechtigte Benutzer standardmäßig an; jedes Schreiben, Verschieben, Löschen, Übertragen, Wiederherstellen oder Freigeben ist **aus, bis die Administration es erlaubt**. Eine Datei freigeben und einen öffentlichen Link anlegen sind zwei getrennte Berechtigungen. Gruppen gewähren nur Rechte; individuelle Ausnahmen (`Erlauben` oder `Verweigern`) haben immer Vorrang.
- **Nextcloud-ACLs gelten immer.** Die App erweitert nie, was eine Person in Nextcloud schon tun kann. Eine optionale Einschränkung pro Ressource kann den MCP-Zugriff einer Person auf bestimmte Ordner, Kalender und Aufgabenlisten begrenzen, bearbeitet auf der Verwaltungsseite selbst.
- **Sensible Dateien per System-Tag vom MCP-Zugriff ausschließen.** Die Administration kann System-Tags wählen (eingeschränkt oder unsichtbar sind empfehlenswert), damit markierte Dateien und Ordner für die Werkzeuge und Ressourcen dieses MCP-Connectors vollständig unsichtbar sind, einschließlich alles unter einem markierten Ordner (die Werkzeuge des Serverprotokolls nur, solange „Text von Protokollmeldungen ausblenden“ an ist). Solange ein Ausschluss-Tag konfiguriert ist, werden Ordnerfreigabe, öffentliche Ordnerlinks, Kopieren eines Ordners und Verschieben eines Ordners in ein anderes Verzeichnis im MCP abgelehnt, damit ein versteckter Nachkomme nicht indirekt sichtbar wird. Im Zweifel bleibt es verborgen: schlägt eine Tag-Abfrage fehl, bleibt das Element verborgen. Sicherungen der App erhalten das Tag, bevor sie Inhalt bekommen.

## 🧰 Funktionen

| Modul | Lesen | Schreiben (jede Aktion braucht eine Admin-Freigabe) |
|---|---|---|
| **Dateien** | auflisten, suchen (Name/Inhalt/Tags/Datum), Vorschauen, Text lesen (TXT/MD, PDF, DOCX, ODT, ODS, XLSX, PPTX), Versionen, Tags, Kommentare, Favoriten | Text bearbeiten, Ordner verwalten, Freigaben und öffentliche Links, löschen (separates Opt-in), Versionen wiederherstellen, Office-Bearbeitung, Hash, Chat-Anhänge speichern |
| **Notizen** | auflisten, lesen, suchen | erstellen, bearbeiten, verschieben, löschen |
| **Kalender** | Kalender und Termine auflisten (Serien, Zeitzonen, Abos) | erstellen, bearbeiten, verschieben, löschen, übertragen, externe Gäste — jeweils Plan zuerst |
| **Kontakte** | Adressbücher auflisten, suchen, Kontakte lesen | erstellen, bearbeiten, löschen (mit verifiziertem Backup) |
| **Aufgaben** | Aufgabenlisten und VTODO-Aufgaben auflisten | erstellen, bearbeiten, abschließen, löschen, Erinnerungen |
| **Deck** | Boards, Spalten, Karten, Labels, Dateiverknüpfungen, Follow-up | Karten erstellen/bearbeiten/verschieben/löschen, Labels verwalten und klonen, Boards und Listen erstellen |
| **Server-Log** | `nextcloud.log` auflisten und zusammenfassen (Admin-Freigabe, maskiert) | — (nur Lesen) |
| **Talk** | Konversationen und Nachrichten | antworten, Direktnachricht, Datei teilen oder zitieren, Konversation erstellen — Plan + Bestätigung |
| **Tables** (optional) | Tabellen, Ansichten, Spalten, freigegebene Zeilen | Zeilen bearbeiten, Schema, Freigaben |
| **Forms** (optional) | Struktur, Links, autorisierte Antworten | Formulare erstellen, Fragen und Optionen punktuell bearbeiten |
| **Polls** (optional) | Umfragen, Optionen, Stimmen, Ergebnisse, Links | erstellen, konfigurieren, Optionen, teilen, einladen |
| **Collectives** (optional) | Seiten auflisten/lesen/suchen, Mitglieder auflisten | Seiten erstellen/bearbeiten/verschieben, Kollektiv erstellen, Mitglieder verwalten |
| **Mail** (optional) | Konten, Ordner, Nachrichten, Threads, Anhangtext | Flags, verschieben, Entwürfe (inkl. HTML), senden, Anhänge speichern, Tags — Plan + Bestätigung |
| **Aktivitäten** (Opt-in) | eigener Activity-Feed | — (nur Lesen) |
| **Benachrichtigungen** (Opt-in) | eigene Benachrichtigungen | verwerfen, an sich selbst senden |
| **Verfügbarkeit** (Opt-in) | Free/Busy und Vorschlägen, eigene Abwesenheit | eigene Abwesenheit setzen |
| **Benutzerstatus** (Opt-in) | eigener Status | eigenen Status setzen |
| **Routinen** (Opt-in) | schreibgeschütztes Dossier zu einem Meeting | Talk-Raum, Agenda, Termin und Deck-Karte erstellen |

Plus:

- **Bestätigung vor jeder Schreibaktion:** Ein Werkzeug, das Daten ändert, läuft nur mit `confirm: true`; ohne läuft es nicht, sondern der Server liefert den Plan. Kein Freigabezustand bleibt auf dem Server gespeichert.
- **MCP-Ressourcen** (`mcp://guide`, `nc://files/{path}`, `nc://notes/{id}`), nach Berechtigungen gefiltert und fail-closed.
- **`mcp_guide`:** Das Modell kann den Server fragen, was jedes Werkzeug tut, welche Parameter und Limits es hat und ob eine Bestätigung nötig ist; sprechende Werkzeugtitel und MCP-Annotationen im Client.
- **Sicherheitsabfragen** für Ressourcen anderer Personen (`confirm_shared: true`); Werkzeuge deaktivierter Apps werden ausgeblendet.
- **Lokalisierte UI** (Englisch, Brasilianisches Portugiesisch, Spanisch, Deutsch); beide MCP-Protokoll-Epochen auf einem Endpunkt.

[Vollständige Funktionsreferenz, Berechtigungsmodell und Sicherheitsdetails](docs/de/features.md)

## ✅ Voraussetzungen

- Nextcloud **34 und 35** werden in 1.6.0 unterstützt. Die App lässt sich weiterhin auf **32 bis 35** installieren (`info.xml` ist unverändert) und behält ihren bestehenden Code für 32/33, aber nichts Neues zielt auf 32 oder 33, und die CI testet nur 34 und 35; Erwähnungen von 32/33 in anderen Abschnitten beschreiben diesen bestehenden Code. Die API-Vertragstests prüfen den ältesten Build von 34 und von 35, mit dem passenden Deck und Talk, bis Deck 1.19 und Talk 25 auf 35
- PHP **8.2+** mit `zip`, `mbstring` und `dom`
- Optionale Apps, nur für ihre eigenen Werkzeuge (verborgen, solange die App deaktiviert ist): Notes, Calendar, Contacts, Deck, Talk (`spreed`), Versionen (`files_versions`, nötig für Bearbeitungen), Gelöschte Dateien (`files_trashbin`, nötig für Löschungen)
- Deck und Talk sind optional: ihre Werkzeuge erscheinen nur, wenn die App in einer unterstützten Version aktiviert ist; eine ältere Version zählt als deaktiviert, ihre Werkzeuge bleiben verborgen, und die Verwaltungsseite sagt, welche Version sie zurückbringt
- Mindestversionen optionaler Integrationen: Mail **5.0.0** (Anhangtext **5.10.11**), Tables **1.0.0**, Forms **5.3.0**, Polls **8.6.3**, Collectives **4.4.0** (NC34), **4.5.0** (NC35), unter **4.8.0**; Kollektive erstellen und Mitglieder verwalten erfordern Teams (Circles) derselben Version. Die App muss für den Akteur aktiv sein; inkompatible/nicht verfügbare APIs verweigern Zugriff. Pins und Werkzeuggrenzen im [technischen README](mcp/README.md).

## 📦 Installation

**Aus dem App Store (empfohlen).** Öffne als Administrierende Person *Apps*, suche **MCP for Cloud** und klicke **Herunterladen und aktivieren**. Im Terminal ist das Gegenstück `sudo -u www-data php /var/www/nextcloud/occ app:install mcp`. Das Paket aus dem Store ist signiert, und Aktualisierungen kommen über den normalen Nextcloud-App-Updater.

**Manueller Build (Alternative, für die Entwicklung).**

1. **Paket bauen** (auf einem beliebigen Rechner mit PHP und Composer):

   ```bash
   cd mcp
   ./scripts/package.sh          # creates build/mcp-<version>.tar.gz
   ```

   Das Skript packt nur Produktionsdateien und prüft das Archiv, einschließlich macOS-Metadaten (`._*`), zusätzlicher Ordner auf oberster Ebene und fehlender Assets.

2. **Auf den Server kopieren und aktivieren:**

   ```bash
   scp build/mcp-<version>.tar.gz user@server:/tmp/
   ssh user@server
   sudo tar -xzf /tmp/mcp-<version>.tar.gz -C /var/www/nextcloud/apps/
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/mcp
   sudo -u www-data php /var/www/nextcloud/occ app:enable mcp
   ```

   Passe Pfade und den Benutzer des Webservers an deine Umgebung an. Mit Docker führst du `occ` im Container aus.

Danach **konfigurieren** unter *Verwaltungseinstellungen → MCP for Cloud* (die App hat einen eigenen Eintrag mit Symbol im Einstellungsmenü): den Dienst einschalten, festlegen, wer sich verbinden darf (einzeln oder über eine native Nextcloud-Gruppe), Schreibrechte dort vergeben, wo sie nötig sind, und die System-Tags wählen, die sensible Dateien vom MCP-Zugriff ausschließen (Personen auf bestimmte Ordner, Kalender und Aufgabenlisten zu beschränken steht in [Ressourcenbereich](#ressourcenbereich)). Die Seite hat fünf Reiter, jeder mit eigener Adresse: **Übersicht** (Endpunkt zum Kopieren, Dienstschalter, App-Version, berechtigte und verbundene Benutzer, aktive Verbindungen und das bearbeitbare Checkout-Upload-Limit in MiB, neben der Obergrenze `post_max_size` von PHP), **Zugriff und Berechtigungen** (die Matrix **Berechtigungen** — mit Suche, Gruppe, Filtern „wer sich verbinden darf / verbunden“ und nach App, fester Namensspalte, einer Stufe pro Modul in jeder Zelle (Keine, Lesen, Bearbeiten, Voll, mit einer Ansicht Vorgänge), nur die echten Ausnahmen markiert, einem Aktionsmenü pro Zeile, einer Auswahlleiste, die mehrere Personen nach einer Bestätigung ändert, die zählt, wer sich ändert, „Rückgängig“ für 10 Sekunden und Blättern oben und unten — und dem Editor **Gruppenberechtigungen**, um *Verbindung möglich* und Modulvorgänge an native Nextcloud-Gruppen zu vergeben, mit Vorschau vor dem Speichern; mit dem Zurücksetzen individueller Ausnahmen auf die Gruppenvererbung (Vorschau, Rückgängig) und einer **Zugriffsprüfung**, siehe [Individuelle Ausnahmen, Zurücksetzen und die Zugriffsprüfung](#individuelle-ausnahmen-zurücksetzen-und-die-zugriffsprüfung); und dem Editor **Ressourcenbereich**, mit der Beschränkung einer Person auf Ordner, Kalender und Aufgabenlisten, siehe [Ressourcenbereich](#ressourcenbereich)), **Clients und Verbindungen** (OAuth-Clients und aktive Verbindungen), **Datenschutz** (**Vom MCP-Zugriff ausgeschlossen**, die System-Tags, die Dateien ausschließen) und **Erweitert** (**Serverprotokoll**: die Gruppen, deren Mitglieder es neben den Administrierenden lesen dürfen, **Protokoll-Datenschutz**: der Schalter, der den Text der Protokollmeldungen ausblendet, solange Dateien per Tag ausgeschlossen sind, und **OCR**).

Gruppen mit Zugriff auf das Serverprotokoll, Gruppenberechtigungen, Richtlinienrevisionen und Ressourcenbereiche liegen in den eigenen versionierten Tabellen der App, automatisch angelegt durch ihre nativen Migrationen, ohne Terminalbefehl. Vorhandene Serverprotokoll-Gruppen aus appconfig werden beim ersten Lesen importiert. Die Verwaltungs-APIs liefern `version`/`revision` bei GET und verlangen sie beim Schreiben; veraltete Speicherungen erhalten 409, ohne gleichzeitige Änderungen zu überschreiben.

## 🔌 Client verbinden

Jeder Client spricht mit derselben URL, `https://cloud.example.com/apps/mcp/`, und authentifiziert sich als die Person, die ihn benutzt, mit deren eigenen Rechten. Nur der Authentifizierungsschritt unterscheidet sich:

| Client | Authentifizierung | Was die Administration vorher tun muss |
|---|---|---|
| **Claude** — claude.ai, Claude Desktop, Cowork, Claude Code | OAuth **Anmelden**, veröffentlichte Identität von Claude (CIMD) | Nichts: `claude.ai` ist standardmäßig erlaubt |
| **ChatGPT** | OAuth **Anmelden**, veröffentlichte Identität von OpenAI (CIMD) | Nichts: `chatgpt.com` ist standardmäßig erlaubt |
| **Gemini CLI** | OAuth mit dem eingebauten nativen Client der App | **Lokale Programme erlauben** anhaken und die `client_id` kopieren |
| **Selbst gehostetes Harness**, das eine `client_id` annimmt und auf die eigene Domain zurückkehrt | OAuth mit einem selbst gehosteten Client, den die Administration hinzufügt | **Client hinzufügen** unter *Selbst gehostete Clients*: benennen, die Redirect-URI des Harness eintragen und seine `client_id` kopieren |
| **Jeder andere MCP-Client** | App-Passwort (HTTP Basic) | Nichts |

### Claude (claude.ai, Claude Desktop, Cowork und Claude Code)

1. *Einstellungen → Connectors → Eigenen Connector hinzufügen*.
2. URL: `https://cloud.example.com/apps/mcp/`.
3. Authentifizierung: **Anmelden** (OAuth), Client: **veröffentlichte Identität von Claude** (CIMD). Keine Header nötig.
4. **Verbinden**: dein Nextcloud öffnet sich, du meldest dich an und klickst **Erlauben**.

`claude.ai` steht von Anfang an in den erlaubten Client-Hosts, auf dem Server ist also nichts zu ändern. Hat eine Administration diese Liste eingeengt, wird Claude mit `invalid_client` abgelehnt, noch bevor die Anmeldeseite aufgeht: bitte sie, `claude.ai` wieder unter *Verwaltungseinstellungen → MCP for Cloud → OAuth-Clients → Erlaubte Client-Hosts* einzutragen.

### ChatGPT

1. Füge in ChatGPT einen neuen Connector für einen MCP-Server hinzu und füge `https://cloud.example.com/apps/mcp/` als URL ein.
2. Authentifizierung: **Anmelden** (OAuth). ChatGPT weist sich mit dem unter `chatgpt.com` veröffentlichten Client-Identitätsdokument aus; die App lädt dieses Dokument, um die registrierten Redirect-URIs zu erfahren. Keine Header, kein App-Passwort.
3. **Verbinden**: dein Nextcloud öffnet sich, du meldest dich an und klickst **Erlauben**.

`chatgpt.com` ist standardmäßig erlaubt, eine noch nie konfigurierte Installation nimmt ChatGPT also schon an. Hat eine Administration die Liste auf andere Hosts eingeengt, wird ChatGPT mit `invalid_client` abgelehnt, bevor die Anmeldeseite aufgeht — bitte sie, `chatgpt.com` wieder unter *Verwaltungseinstellungen → MCP for Cloud → OAuth-Clients → Erlaubte Client-Hosts* einzutragen.

### Gemini CLI

Zwei Schritte, einer durch die Administration und einer durch die Person, ohne Terminal auf dem Server.

**Administration** — *Verwaltungseinstellungen → MCP for Cloud → OAuth-Clients*:

1. **Lokale Programme erlauben (native Clients)** anhaken. Standardmäßig ist es aus.
2. Der Abschnitt zeigt dann die `client_id` zum Kopieren — `nextcloud-mcp-native` — und die Redirect-URIs, die er annimmt.

**Benutzer** — lege `~/.gemini/settings.json` auf dem eigenen Rechner an oder bearbeite sie:

```json
{
  "mcpServers": {
    "nextcloud": {
      "url": "https://cloud.example.com/apps/mcp/",
      "oauth": {
        "clientId": "nextcloud-mcp-native"
      }
    }
  }
}
```

3. Führe in der Gemini CLI `/mcp auth` aus (oder `/mcp auth nextcloud`).
4. Dein Nextcloud öffnet sich im Browser: anmelden und **Erlauben** klicken. Die Gemini CLI lauscht auf einem freien Port, den sie selbst gewählt hat, der Browser kehrt also zu `http://localhost:<port>/oauth/callback` zurück. Die App akzeptiert `http://localhost/oauth/callback`, `http://127.0.0.1/oauth/callback` und `http://[::1]/oauth/callback` und ignoriert den Port bei Loopback-Adressen (RFC 8252 7.3), der zufällige Port passt also trotzdem.

Warum ein eingebauter Client: die Gemini CLI hat kein veröffentlichtes Client-Identitätsdokument, die App liefert deshalb einen festen öffentlichen Client für lokale Programme. Seine ID ist für alle auf der Instanz gleich, und das ist unbedenklich, weil sie allein nichts gewährt — Anmeldung, Berechtigung, persönliche Verbindung, Freigaben der Administration, Einwilligungsbildschirm und PKCE gelten weiter. Den Schalter auszuschalten stoppt auch den Tausch eines Authorization-Codes und das Erneuern eines Tokens.

### Selbst gehostete Harnesses (eigene Weiterleitungs-URI)

Für ein MCP-Harness, das du selbst betreibst (auf der eigenen Domain), das OAuth unterstützt und eine `client_id` eingeben lässt, aber kein eigenes Client-Identitätsdokument veröffentlicht. Ein Harness, das eines veröffentlicht, braucht nur seinen Host in **Erlaubte Client-Hosts**.

**Administration** — *Verwaltungseinstellungen → MCP for Cloud → OAuth-Clients*:

1. Unter **Selbst gehostete Clients (eigene Weiterleitungs-URIs)** auf **Client hinzufügen** klicken. Standardmäßig gibt es keine, und keines wird akzeptiert, bevor eines hinzugefügt ist.
2. Einen **Namen** geben, zum Beispiel `QwenPaw`. Personen sehen diesen Namen auf dem Einwilligungsbildschirm („QwenPaw den MCP-Zugriff mit deinem Konto erlauben?“) und in ihren Verbindungen. Er muss eindeutig sein und höchstens 64 Zeichen haben.
3. Unter **Zugelassene Weiterleitungs-URIs** die Callback-URL des Harness eintragen, eine pro Zeile, genau so, wie das Harness sie sendet (zum Beispiel `https://harness.example.com/oauth/callback`), und **Speichern** klicken. Jede muss eine absolute `https`-URI ohne Benutzername, `*` oder `#fragment` sein, bis 2000 Bytes; einfaches `http` wird nur für Loopback-Adressen akzeptiert (`127.0.0.1`, `localhost`, `[::1]`). Von 1 bis 20.
4. Die nach dem Speichern gezeigte `client_id` kopieren, zum Beispiel `nextcloud-mcp-custom-3f9c2a7b1d04`. Jeder Client erhält eine eigene zufällige ID, die sich beim Umbenennen nicht ändert.

Einen Client pro Harness hinzufügen: jeder hat eigenen Namen, eigene Redirect-URIs, eigene Einstellung **Aktiviert** und eigene `client_id`, einer kann also ausgeschaltet oder gelöscht werden, ohne die anderen zu berühren. Höchstens 20 Clients.

**Im Harness**: einen MCP-Server mit der URL `https://cloud.example.com/apps/mcp/` hinzufügen, OAuth wählen und die Client-ID auf die kopierte `client_id` setzen, ohne Client-Secret (es ist ein öffentlicher Client mit PKCE). Das Verbinden öffnet dein Nextcloud: anmelden und **Erlauben** klicken; der Einwilligungsbildschirm zeigt den Namen des Clients, sagt, dass die Administration ihn hinzugefügt hat, und nennt den Host, zu dem er zurückkehrt.

Die Redirect-URI muss zeichenweise zu einer URI dieses Clients passen — ein anderer Pfad, eine andere Query, ein anderer **Port** (auch bei `127.0.0.1`, `localhost` und `[::1]`: `http://127.0.0.1:8080/cb` registrieren, und nur Port 8080 kehrt zurück) oder ein abschließender Schrägstrich, oder die URI eines anderen Clients, wird abgelehnt, bevor die Anmeldeseite kommt. **Aktiviert** abwählen, den Client löschen oder eine seiner URIs entfernen widerruft jede Verbindung, jeden Code und jedes Refresh-Token dieses Clients, und nur dieses Clients (die anderen Clients derselben Personen bleiben verbunden): die Änderung und das Löschen sind ein Alles-oder-nichts-Schritt, kann der Server sie nicht löschen, wird die Änderung auch nicht gespeichert. Eine schon offene Einwilligungsseite, ein Code-Tausch oder ein Refresh, der vor der Änderung begann, gelingt danach nie, und ein wieder eingeschalteter Client oder eine wieder hinzugefügte URI holt eine alte Verbindung oder eine alte Einwilligungsseite nicht zurück: neu verbinden. Umbenennen, eine URI hinzufügen oder aktivieren meldet niemanden ab. Eine Speicherung von einer veralteten Seite (ein anderes Fenster oder eine andere Administration hat zuerst gespeichert) wird abgelehnt und die Seite neu geladen, sie kann einen Client also nie wieder einschalten oder eine entfernte URI zurücklegen. Die `client_id` gewährt allein nichts: Anmeldung, Berechtigung, persönliche Verbindung, Freigaben der Administration, Einwilligung und PKCE gelten weiter.

### Administratoren: OAuth-Clients

*Verwaltungseinstellungen → MCP for Cloud → OAuth-Clients* entscheidet, welche Clients sich verbinden dürfen, ohne Terminalschritt:

- **Erlaubte Client-Hosts** — die Hosts, deren veröffentlichtes Client-Identitätsdokument die App herunterladen will, durch Kommas getrennt; standardmäßig `claude.ai` und `chatgpt.com`. Nur genaue Hostnamen: kein `https://`, kein Port, kein Pfad, kein `*`, und mindestens ein Host muss bleiben. Der Host ist der in der URL, die der Client als `client_id` benutzt. Speichern ersetzt die ganze Liste. Das Entfernen eines Hosts widerruft dessen bestehende Verbindungen, ausstehende Einwilligungsseiten, Autorisierungscodes sowie Zugriffs- und Refresh-Tokens. Wird der Host wieder hinzugefügt, ist eine neue Autorisierung erforderlich; alte Zugangsdaten bleiben widerrufen.
- **Lokale Programme erlauben (native Clients)** — schaltet den oben beschriebenen Client `nextcloud-mcp-native` frei und zeigt die `client_id` und die akzeptierten Redirect-URIs zum Kopieren.
- **Selbst gehostete Clients (eigene Weiterleitungs-URIs)** — die oben beschriebenen Clients, jeder mit Namen, Einstellung **Aktiviert**, `client_id` und den genauen Redirect-URIs, zu denen er zurückkehren darf, einschließlich Port.

Wie sich die drei Arten unterscheiden: ein Client, der ein Identitätsdokument veröffentlicht (Claude, ChatGPT), muss seinen Host in **Erlaubte Client-Hosts** haben; der **native Client** (Gemini CLI und andere lokale Programme) ist ein fester Client, der nur zu `http://localhost`, `http://127.0.0.1` oder `http://[::1]` unter `/oauth/callback` zurückkehren und seinen Port wählen darf, weil er ihn nicht im Voraus kennt (RFC 8252 7.3); ein **selbst gehosteter Client** kehrt nur zu den genauen URIs zurück, die die Administration für ihn registriert hat, und erhält nie die Ausnahme des freien Ports. App-Passwörter (HTTP Basic) sind von jedem OAuth-Client unabhängig: einen Client zu löschen widerruft sie nicht, und sie werden unter *Persönliche Einstellungen → Sicherheit* widerrufen.

Diese Schalter sind nur für die Administration und CSRF-geschützt, und sie melden eine abgelehnte Speicherung. Eine selbst gesetzte Konfiguration wird von den Vorgaben nicht überschrieben: ein vor 0.8.0 gespeicherter Wert `oauth_client_hosts` wird weiter so verwendet.

### Andere MCP-Clients (App-Passwort)

Lege unter *Persönliche Einstellungen → Sicherheit* ein App-Passwort an, schalte die Verbindung unter *Persönliche Einstellungen → MCP for Cloud* ein und konfiguriere den Client dann mit der URL oben und HTTP-Basic-Auth (`username:app-password`). Kurze Prüfung:

```bash
curl -u 'alice:APP-PASSWORD' \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"0"}}}' \
  https://cloud.example.com/apps/mcp/
```

### Zugriff widerrufen

- **Benutzer**: *Persönliche Einstellungen → MCP for Cloud → Trennen* blockiert die nächste Anfrage und widerruft OAuth-Tokens. Dieselbe Seite listet die eigenen OAuth-Clients der Person (Client, angemeldet, läuft ab) mit **Widerrufen** für jeden. App-Passwörter werden unter *Sicherheit* widerrufen.
- **Administration**: die Berechtigung entziehen (einzeln oder durch Entfernen der Gruppenberechtigung bzw. der Gruppenmitgliedschaft) oder den Dienst ausschalten. Beides gilt bei der nächsten Anfrage. *Verwaltungseinstellungen → MCP for Cloud → Aktive Verbindungen* listet jede OAuth-Verbindung (Benutzer, Client, angemeldet, läuft ab) und widerruft eine, oder alle einer Person, auf einmal; die Person kann sich wieder anmelden, solange sie sich verbinden darf.

## 🔒 Sicherheit

- **Anmeldung mit deinem eigenen Nextcloud-Konto** (OAuth für claude.ai und andere, App-Passwörter für weitere Clients) — keine geteilten Passwörter, keine weiten Tokens; nichts verlässt deinen Server, was der Admin nicht erlaubt hat.
- **Admin hat die Kontrolle:** Service-Schalter, Nutzerberechtigung, Benutzer-×-Berechtigungsmatrix und Gruppenfreigaben; jede Schreibaktion ist aus, bis sie freigegeben wird, individuelle Overrides gewinnen immer.
- **Nextcloud-ACLs gelten immer;** ein optionaler Ressourcenbereich kann den Zugriff einschränken, System-Tag-Ausschlüsse verbergen sensible Dateien vollständig (fail-closed).
- **Ohne deine ausdrückliche Bestätigung** (`confirm: true`) wird nichts geschrieben; der Server speichert keinen Freigabezustand, keine Tokens, keine Datensätze.

[Sicherheitsmodell, Garantien, Grenzen und Ausschlüsse in der Funktionsreferenz](docs/de/features.md#security)

## 🛠️ Entwicklung

Lies vor einem substanziellen Änderungsvorschlag den [Contributing-Guide](CONTRIBUTING.de.md) (auch auf [English](CONTRIBUTING.md), [Español](CONTRIBUTING.es.md), [Português (Brasil)](CONTRIBUTING.pt-BR.md)). Quickstart: `cd mcp && composer install`. Entwicklerdokumentation: [docs/en/README.md](docs/en/README.md).

## 📜 Änderungsprotokoll

Siehe [`CHANGELOG.md`](CHANGELOG.md).

## ⚖️ Lizenz

AGPL-3.0-or-later, mit der zusätzlichen Zuschreibung nach Abschnitt 7(b) in [NOTICE](NOTICE). Die vollständige Lizenz steht in [LICENSES/AGPL-3.0-or-later.txt](LICENSES/AGPL-3.0-or-later.txt). Bewahre die Zuschreibung an Sintax auf der Verwaltungsseite, in der Dokumentation und in den Copyright-Hinweisen, wenn du weitergibst oder geänderte Versionen über ein Netz verfügbar machst.

## 🙌 Danksagungen

Das Paket enthält Smalot PdfParser, Symfony Polyfill Mbstring und den Composer-Autoloader. Versionen, Lizenzen, Copyright und Entwicklungsabhängigkeiten stehen in [THIRD-PARTY-NOTICES.md](mcp/THIRD-PARTY-NOTICES.md).

**Beitragende:**

- @Beluluz (HTML-Mailentwürfe, [#30](https://github.com/sintax-tech/mcp-for-nextcloud/issues/30))
- @cfriedrichh (Mail-Anhänge in Dateien speichern, [#36](https://github.com/sintax-tech/mcp-for-nextcloud/issues/36))
- @johkoenig (Dateilese-Limit, jetzt konfigurierbar, [#33](https://github.com/sintax-tech/mcp-for-nextcloud/pull/33); Team-Ordner-Verschiebungen, Server-Icons und Mail-Synchronisationshinweise, [#46](https://github.com/sintax-tech/mcp-for-nextcloud/pull/46), [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51), [#54](https://github.com/sintax-tech/mcp-for-nextcloud/pull/54), [#60](https://github.com/sintax-tech/mcp-for-nextcloud/pull/60); Changelog im App-Manager, [#32](https://github.com/sintax-tech/mcp-for-nextcloud/issues/32))
- @marcjoancr (Architekturvorschlag für Capability-Module, [#14](https://github.com/sintax-tech/mcp-for-nextcloud/pull/14))
- @matt-ek (Deutsche Übersetzung, [#10](https://github.com/sintax-tech/mcp-for-nextcloud/issues/10); Prüfung der versteckten Tags, [#4](https://github.com/sintax-tech/mcp-for-nextcloud/issues/4))
- @michael-heuer (ODS-Textextraktion, [#79](https://github.com/sintax-tech/mcp-for-nextcloud/pull/79))
- @mturgeonferland (Unteraufgaben in den Tasks-Werkzeugen, [#18](https://github.com/sintax-tech/mcp-for-nextcloud/pull/18); Codebasis für den Aufgabenstatus, [#29](https://github.com/sintax-tech/mcp-for-nextcloud/pull/29))
- @NightDragon1 (Root-Sichtbarkeitsprüfung, [#5](https://github.com/sintax-tech/mcp-for-nextcloud/pull/5))
- @nkboedecker (abonnierte Kalender, [#51](https://github.com/sintax-tech/mcp-for-nextcloud/pull/51))
- @Roman991 (Deck-Label-Verwaltung, [#37](https://github.com/sintax-tech/mcp-for-nextcloud/pull/37))
- @Zegorax (vom Administrator registrierte OAuth-Clients, [#8](https://github.com/sintax-tech/mcp-for-nextcloud/pull/8))

## Über Sintax

Entwickelt und gepflegt von [Sintax](https://sintax.tech).

- Website: https://sintax.tech
- GitHub: https://github.com/sintax-tech
- Kontakt: contato@sintax.tech
- Weitere Nextcloud-Apps von Sintax: [MCP for Cloud](https://apps.nextcloud.com/apps/mcp) · [Audiolog](https://apps.nextcloud.com/apps/audiolog)
