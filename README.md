# GitUp
> **Version:** 2026.12.15.01

Hanterar automatiska uppdateringar för GitHub-hostade plugins och teman.

En WordPress-plugin som hanterar **automatiska uppdateringar** för plugins och teman via **GitHub Releases**.

## Funktioner

- 🔄 **Plugin-uppdateringar** – Hookar in i WordPress egna uppdateringssystem och jämför installerad version med senaste release-tag.
- 🎨 **Tema-uppdateringar** – Stöd även för teman (visas på *wp-admin/update-core.php*).
- 📦 **Säker installation** – Ser till att zip-filen packas upp i rätt mapp (utan att mappnamnet får med taggen).
- 🪵 **Loggning** – Skriver detaljerad logg till `debug.log` när `WP_DEBUG` är på.
- 🔑 **Privata repos** – Stöd för GitHub Personal Access Token (PAT) så att privata repos kan uppdateras.
- ⚙️ **Inställningssida** – Admin-sida som visar installerade plugins/teman, senaste release och möjlighet att manuellt installera valfri tag.
- 🧪 **Testknapp** – Verifiera att token fungerar direkt i admin.
- ✅ **Förhandsreleaser (valfritt)** – Kan inkludera prereleases (beta/rc) i både UI och automatiska uppdateringar.
- 📧 **E-postvarning** – Skickar mail till admin om token blir ogiltig (max en gång per dygn).
- 🟢 **Statusindikatorer** – Visar senast verifierad tid och när token uppdaterades direkt i admin.
- 🚀 **Installation från GitHub-URL** – Inspektera ett okänt GitHub-repo och installera det som plugin eller tema direkt från en URL.

## Installation

1. Klona eller ladda ner detta repo till `wp-content/plugins/gitup`.
2. Aktivera tillägget i WordPress admin.
3. Navigera till **Verktyg → GitHub-uppdateringar** för att konfigurera.

## Skärmdumpar

1. Inställningssidan – visar installerade plugins/teman, versioner och dropdown för releaser.  
   ![Inställningssidan](assets/images/screenshots/settings.png)

2. Uppdateringsfliken – hur pluginet visas under **wp-admin/update-core.php** med release notes.  
   ![Update-core](assets/images/screenshots/update-core.png)

3. Pluginlistan – ikon, version, "Visa uppgifter"-länk och tokenvarning.  
   ![Pluginlistan](assets/images/screenshots/plugin-list.png)

## Konfiguration

Kräver WordPress 6.8 eller senare och PHP 7.4 eller senare. Riktade tester körs mot WordPress 6.8, 7.1.2 och 7.2-beta5. PHP 7.4-kompatibilitet kontrolleras med syntax- och kompatibilitetsanalys; regressionssviten körs med PHP 8.4. Fullständig kompatibilitet med alla mellanliggande miljöer är inte testad.

### Behörigheter

- GitUp-menyn kräver `update_core`, som tidigare.
- Pluginreleaser och deras privata metadata kräver `update_plugins`.
- Temareleaser och deras privata metadata kräver `update_themes`.
- Inställningar, tokenhantering, **Refresh list** och **Clear GitHub cache** kräver `manage_options`.
- En användare som bara hanterar inställningar öppnar Settings som standard och kan inte läsa uppdateringslistorna.
- Bakgrundskontroller av uppdateringar fortsätter utan inloggad användare.

| Inställning | Beskrivning |
|-------------|-------------|
| **GitHub Token** | (Valfritt) Personal Access Token för att hämta privata repos eller öka API-limit. |
| **Tillåt förhandsreleaser** | När ibockad inkluderas även prereleases i jämförelse och UI. |

> **Tips:** Skapa en token via [GitHub → Settings → Developer settings → Personal access tokens](https://github.com/settings/tokens). Scope `repo` krävs för privata repos, annars räcker en token utan extra scope.

> **Notis:** Om token blir ogiltig visas en röd varning i admin och ett mail skickas till sidans admin-adress. Varningen döljs automatiskt efter att en ny token sparats, tills den verifierats via GitHub.

## Så funkar det

- **När WordPress kollar efter uppdateringar** (via admin eller WP-Cron) hämtar tillägget senaste release-tag från GitHub för varje plugin/tema med en giltig `UpdateURI`.
- Resultatet cache:as (1h vid lyckad tag, 5min vid fel/N/A) så att sidan inte blir långsam.
- Om en nyare version hittas skickas den in i WordPress egna uppdaterings-API, så att den syns på *wp-admin/update-core.php*.

## Viktiga beslut

### GitHub-URL:er som stöds

- GitUp normaliserar repo-URL:er till full GitHub-URL utan trailing slash.
- Giltiga repos måste peka på riktiga GitHub-hosts, i praktiken `github.com` eller `www.github.com` för repo-URL:er.
- Paket hämtas via `codeload.github.com` och API-anrop går via `api.github.com`.
- Releasetaggar URL-encodas alltid vid pakethämtning, så även taggar med t.ex. `/` eller mellanslag fungerar.

### Releases och prereleases

- Standardläge använder stabil release-logik och exkluderar prereleases.
- Om `Tillåt förhandsreleaser` är aktiverat används samma prerelease-beteende i både UI och auto-uppdateringar.
- Om vanliga releases saknas faller GitUp tillbaka till Git tags.
- Versionsjämförelser normaliserar ledande `v`, så `v1.2.3` och `1.2.3` behandlas som samma version.

### Manuella installationer

- Manuella plugin- och temainstallationer litar inte på postade `repo`-värden från formuläret.
- GitUp slår i stället upp repo från installerat plugin/tema på serversidan och verifierar att vald tagg faktiskt finns i release-listan innan installation startar.
- Pluginuppdateringar installeras tillbaka till samma pluginmapp.
- Temauppdateringar följer WordPress theme-upgrader-flöde och ser till att temarot, destination och stylesheet hålls stabila även när aktivt tema uppdateras.

### Token och privata repos

- Publika repos fungerar utan token, men privata repos kräver en giltig GitHub-token.
- Tokenstatus normaliseras till samma tillstånd i admin, Site Health och release-/repohantering: `missing`, `unknown`, `valid`, `invalid`, `expired`.
- Vid `401` markeras token som ogiltig och GitUp kan visa admin-notice samt skicka varningsmail högst en gång per dygn.
- Vid `403` behandlas det i första hand som rate limiting och visas separat från vanliga "inga releaser"-fall.

### Loggning och testning

- Debug-loggning är avsiktligt koncentrerad kring HTTP, source selection, package options och upgrader-resultat.
- En lättviktig regressionssvit finns i `tests/` och kan köras med `php tests/run.php`.
- Testsviten täcker bland annat versionslogik, URL-byggande, release/cache, Site Health-status och känsliga theme-upgrader-hooks.

## Manuell installation av release

På inställningssidan visas en tabell med:
- Plugin/tema
- Installerad version
- Senaste release (hämtad från GitHub)
- Dropdown för att välja tag
- **Installera-knapp** för att köra WP Upgrader direkt

## Installation från GitHub-URL

GitUp kan även installera plugin eller tema direkt från en GitHub-URL för komponenter som inte redan är installerade. Användbart för:

- första installationen av ett tredjeparts plugin eller tema som distribueras via GitHub
- migration från en gammal plugin-identitet till en ny (t.ex. namn- eller repobyte)
- återinstallation efter en avaktivering

### Flödet

1. Gå till **Verktyg → GitUp → Install from URL**.
2. Klistra in en GitHub-URL (eller bara `owner/repo`). En tagg kan ingå i URL:en (`/tree/<tag>`, `/releases/tag/<tag>` eller `/archive/refs/tags/<tag>.zip`) — annars används senaste release automatiskt.
3. Klicka **Inspect repository**. GitUp hämtar releases-listan och inspekterar repo:t vid vald tagg via GitHub Contents-API:t för att avgöra om det är ett plugin, ett tema, båda eller varken-eller.
4. Klicka **Install as plugin** eller **Install as theme**. Vid `both` (både `Plugin Name:`- och `Theme Name:`-header hittades) visas båda knapparna.

### Vad som verifieras

- URL:en måste peka på `github.com` eller `www.github.com`. SSH-URL:er, gist, raw och enterprise-hosts avvisas direkt.
- Vald tagg måste finnas i repo:ts releases-lista (samma server-side-validering som vid manuell installation av befintligt plugin/tema).
- Capability gating: `install_plugins` för plugin, `install_themes` för tema. `DISALLOW_FILE_MODS` blockerar funktionen helt med ett tydligt felmeddelande.
- Nonce binder repo-URL + tagg + typ så att dolda formulärfält inte kan manipuleras.

### Efter installation

GitUp förlitar sig helt på `Update URI`-headern för att hantera framtida uppdateringar — det finns ingen sidoregistrering. Saknas headern visas en notis efter installationen som påminner om att lägga till den i komponentens huvudfil, annars kan GitUp inte auto-uppdatera den senare.

## Loggning & Felsökning

När `WP_DEBUG` är på loggar tillägget:
- GitUps egna GitHub-anrop och svarskoder
- Om autentisering användes, utan att logga token eller requestheaders
- Hittade versioner och jämförelser
- Eventuella fel vid hämtning eller uppackning

Loggen hittar du i `wp-content/debug.log`.

## Utveckling

- Kod följer PSR-4 och är kraftigt kommenterad för att underlätta felsökning.
- Updateringslogiken finns i `gitup-updater.php`.
- Admin/UI i `options.php`.

## Lokala utvecklingsinstallationer

När WordPress anger miljötypen `local` hämtar GitUp inga automatiska uppdateringar och döljer egna uppdateringserbjudanden, även identifierade äldre cacheposter. Befintliga GitUp-hanterade komponenter får inte skrivas över i local. Explicit nyinstallation till en ledig mapp samt token- och repoinspektion kan fortfarande användas.

Symlänkade GitUp-hanterade plugins och teman skyddas mot överskrivning i alla miljöer, även vid manuell uppdatering och när ett annat paket används. Andra leverantörers paket, destinationspolicy och cacheposter ändras inte. En operation stoppas dock om delad staging eller temporär backup kan nå ett känt GitUp-mål via en länk eller överlappande sökväg; detta gäller även en främmande installation utan GitUp-markör. Markerade egna cacheposter kan identifieras även när huvudfilen saknas. För en välformad äldre pluginpost kan ett saknat obligatoriskt pluginfält kompletteras från den validerade cachenyckeln utan att posten därmed räknas som GitUp-ägd eller ger nya token-/paketrättigheter. Omarkerad proveniens utan läsbar header förblir tvetydig och raderas inte blint. Inget generellt `.git`-förbud införs: en vanlig checkout i produktion kan fortfarande uppdateras. Säkerhetskopiera lokala ändringar före uppdatering utanför local.

## Kända Begränsningar

- Kräver att plugins och teman deklarerar `UpdateURI` i pluginets huvudfil respektive temats `style.css`.
- Root-level single-file plugins stöds inte, eftersom en säker uppgradering kräver en egen pluginmapp.
- Endast GitHub-stöd (ej GitLab, Bitbucket etc).
- Med beta/rc tillåtet väljs högsta version bland hämtade icke-draft-releaser. Stable-läget använder GitHubs `/releases/latest`. Tagg-fallback sorteras efter version inom vald kanal. Endast en API-sida hämtas; äldre releaser/taggar utanför sidan ingår inte i jämförelsen.

## Nästa steg

- Lägg till fler tester för admin-post-flöden och integrationsfall i riktig WordPress-miljö.
- Säkerställ tydlig synlighet för GitUps tester i Site Health.
- Överväg att begränsa GitHub-anrop till explicita uppdateringsflöden och andra mindre prestandaförbättringar i admin.

## Changelog

### 2026.12.15.01

- Kända mål från validerad cache skyddas även när huvudfilen saknas, vid slutliga destinations- och aliaskollisioner. Numeriska temanycklar och motsvarande cachefält hanteras i skyddskontrollen. Cachebevis används enbart för att neka osäkra filändringar, inte för att ge paket- eller tokenrättigheter. Vid oklar ägare bevaras posten; ett saknat obligatoriskt pluginfält kan kompletteras separat utan att ägandet ändras.
- Automatiska GitHub-uppdateringskontroller och egna erbjudanden stängs av när WordPress anger miljötypen `local`. Identifierade egna importerade cacheposter filtreras även vid läsning; andra leverantörers poster bevaras.
- Befintliga GitUp-hanterade mål skyddas mot överskrivning i local. Symlänkade mål, föräldrasökvägar och länkar inne i komponentträdet kontrolleras inför mutation i alla miljöer, även vid manuell/bulk-uppdatering och alternativ paketväg. Nyinstallation till ledigt mål samt explicit token- och repoinspektion kan fortsatt användas.
- Egna pluginposter får korrekt `plugin`-basename och Core-metadata, även när identifierade äldre cacheposter läses. Temaformat och GitUps logga bevaras. Käll-/destinationshooks avgränsas till GitUp-operationer och slutdestination, backupkälla och backupdestination kontrolleras före filändring. Stagingområdet kontrolleras före Cores uppackning och rensning.
- Råa upgrader-extrafält och paketoptionsdata dumpas inte längre i debugloggen. API-, TLS-, redirect-, paket-/ZIP-, capability- och nonce-skydd är bevarade. Inga nya runtimeberoenden eller databasmigreringar.
- Inget generellt `.git`-förbud införs. Vanliga Git-checkouts utanför local kan fortfarande uppdateras; säkerhetskopiera egna ändringar. Filsystemskontroller är inte atomiska mot en annan process som samtidigt kan ändra målet.
- Isolerade syntetiska enhetstester täcker skyddskontrakten. De verifierar inte en full uppgraderingskedja eller beteendet på kundsajter. Full WCAG 2.2 AA-granskning är inte genomförd.
- Ta aktuell återställbar backup före installation. Återställ vid behov pluginfiler från `2026.12.02.01` utan avinstallation så att inställningar bevaras. Den versionen behåller API-skydden men saknar de nya local-/symlänksspärrarna; pausa därför GitUp-uppdateringsförsök i utvecklingsmiljön vid återställning.

### 2026.12.02.01

- GitUps egen rad i WordPress uppdateringslista visar nu den befintliga GitUp-loggan via Core-metadata, med lokal SVG och PNG-fallback. Det fungerar även i en omdöpt installationsmapp, exempelvis `rg-git-updater`. Andra tilläggs ikoner och den gemensamma Update Plugins-knappen påverkas inte.
- En redan installerad äldre GitUp skapar fortfarande sin gamla uppdateringsrad. Efter installation av denna version lämnas loggan när nästa uppdateringskontroll skapar eller uppdaterar GitUps uppdateringspost i cachen; själva uppdateringen till denna version kan därför fortfarande visas med standardikonen.
- Inga ändringar av autentisering, GitHub API-anrop, installation eller databasschema. Version- och paketval är oförändrade, och säkerhetsrättningen från `2026.12.01.01` är bevarad.
- Core-rendering är verifierad i isolerade syntetiska prov på WordPress 6.8 och 7.1.2 med PHP 8.4.28 WASM, i vanlig och omdöpt katalog. Webbläsar-/pixelvisning, faktisk bildhämtning och verklig målmiljö är inte verifierade av dessa prov. Ingen WCAG 2.2 AA-releasegranskning ingår.
- Ta en aktuell säkerhetskopia före installation. Återställ vid behov pluginfilerna från `2026.12.01.01` utan att avinstallera; inställningarna ska bevaras. Den versionen behåller API-skydden men saknar ikonkopplingen i uppdateringslistan.

### 2026.12.01.01

- Säkerhetsfix: GitUps GitHub API-anrop använder en gemensam kontroll som endast tillåter HTTPS till exakt `api.github.com`, utan userinfo, alternativ port eller tvetydiga URL-tecken. Redirects är avstängda och TLS-certifikat verifieras uttryckligen. Detta gäller release- och tagglistor, installationsförhandsvisning, repots synlighet och båda tokenkontrollerna.
- Paketnedladdningens befintliga skydd är oförändrade: autentisering skickas endast för ett exakt GitUp-ägt codeload-paket, redirects tillåts inte och svaret måste klara ZIP-kontrollen.
- Regressionstester täcker felaktiga mottagare, redirect- och transportfel, säkerhetsargument och normala flöden för flera godtyckliga privata syntetiska repos. Ingen tokenläcka har observerats i de isolerade proven; inga riktiga tokens används.
- Isolerade syntetiska installations-, uppdaterings- och återställningsprov har passerat på WordPress 6.8 och 7.1.2 med PHP 8.4.28 i WASM. Proven använder simulerade GitHub-svar och verifierar inte riktiga GitHub-konton, driftmiljöer eller andra PHP-versioner.
- Inga databasmigreringar eller ändrade behörigheter. Ingen WCAG 2.2 AA-releasegranskning ingår.
- Ta en aktuell säkerhetskopia före installation. Återställ vid behov GitUps pluginfiler från `2026.11.19.01` utan att avinstallera; inställningarna ska bevaras. Den tidigare versionen återinför bristen i API-anropens mottagar- och redirectskydd och bör därför endast användas som tillfällig återställning.

### 2026.11.19.01

- Temats detaljruta, versionslista och uppdateringsstatus följer samma valda releasekanal. Med beta/rc aktiverat visas förhandsutgåvor även i detaljrutan.
- Releaser och tagg-fallback sorteras med GitUps versionsjämförelse innan resultatet begränsas. `0.1.1-beta.12` väljs därför före `0.1.1-beta.9` även om GitHub returnerar beta.9 först och gränsen är 1.
- Originaltaggen, inklusive ledande `v`, bevaras för paketnedladdningen. Tagg-fallback markerar också förhandsutgåvor korrekt.
- Versionsmärkta cachenycklar ersätter tidigare release- och senaste-tagg-cache automatiskt, även för redan begränsade listor. Prefetch och Site Health använder samma nycklar.
- Sex nya regressionstester med flera scenarier täcker releasekanaler, API-ordning, gränser, tagg-fallback, `v`-prefix, befintlig cache, detaljruta, rullista och uppdateringsmotor.
- Inga databasmigreringar eller ändrade behörigheter. Endast en API-sida hämtas. Ingen WCAG 2.2 AA-granskning ingår i denna release.
- Ta en aktuell säkerhetskopia före installation. Återställ vid behov GitUps pluginfiler från `2026.11.11.01` utan att avinstallera; inställningarna ska bevaras. Den tidigare versionen återinför de två releasevalsfelen.

### 2026.11.11.01

- Säkerhetsfix: användare med enbart `update_core` kan inte längre läsa privata plugin- och temareleaser med sajtens GitHub-token. Behörighet kontrolleras innan komponenter räknas upp eller data hämtas från GitHub eller cache.
- Säkerhetsfix: temainstallationer och uppdateringar avbryts vid tvetydiga temakataloger, namnkollisioner, osäkra mappnamn eller misslyckat namnbyte. Paketet kan inte fortsätta med ett annat temas mappnamn; faktisk målplats kontrolleras och installationen behåller rätt temarot.
- Plugin- och temalistor följer respektive uppdateringsbehörighet. Global cachetömning och refresh kräver `manage_options`.
- Install from URL respekterar WordPress gemensamma policy för filändringar, inklusive `file_mod_allowed`.
- Återställning av aktivt tema efter manuell uppdatering använder nu WordPress aktuella `switch_theme`-anrop med stylesheet som enda argument, även för barnteman.
- Innehåller tidigare beta-/RC-förbättringar för installation från URL, pakethämtning, destinationsmappar, återaktivering, tokenhantering och rensning vid avinstallation.
- Kräver explicit `Update URI`; `ThemeURI` räcker inte som uppdateringskälla. Plugins som ligger som en ensam fil i pluginroten uppdateras inte av GitUp.
- Inga databasmigreringar. Säkerhetskopiera pluginfilerna och databasen före installation. Återställ kod från en säkerhetskopia om en uppgradering misslyckas; äldre versioner återinför de rättade säkerhetsbristerna.
- Tillgänglighetsgranskning enligt WCAG 2.2 AA ingår inte i denna säkerhetsrelease, enligt ägarens beslut 2026-11-11.

### 2026.09.15.01-rc

- Härdar paketvalidering, destinationsmappar och tokenhantering för GitHub-uppdateringar.
- Kräver explicit `Update URI`, begränsar PAT till registrerade GitUp-anrop och rensar sparade secrets vid avinstallation.
- Rapporterar misslyckad återaktivering efter pluginuppgradering och utökar regressionssviten för säkerhets- och uppgraderingsflöden.
- Exkluderar tester, granskningsunderlag och utvecklingsfiler från releasepaketet.

### 2026.05.22.03-beta
- **Fixar svenska översättningen:** `languages/sv_SE.mo` har aldrig kompilerats om sedan rebrandingen från `rg-git-updater` till `gitup`, vilket gjort att alla installerade sajter visat "RG GitUp" i menyn, sidtiteln och plugin-radens namn trots att källkoden sedan länge säger "GitUp". `.po`-filen dedupliceras och `.mo` regenereras från den så att översättningen blir konsekvent med koden.

### 2026.05.22.02-beta
- Slimmar ned preview-transientet (install-from-URL) till `tag` + `prerelease` per release så att payload:en inte trycks bort av object caches med max-value-limit.
- Lägger till `gitup_log()`-spår runt `set_transient`/`get_transient` i preview-flödet för enklare stage-debug.

### 2026.05.22.01-beta
- Ny flik **Install from URL** under Verktyg → GitUp som installerar plugin eller tema direkt från en GitHub-URL.
- Två-stegsflöde: paste URL → inspect (visar repo, vald tagg, detekterad typ, releaser) → confirm (separata "Install as plugin"/"Install as theme"-knappar).
- Typdetektering via GitHub Contents-API: kollar `style.css` för `Theme Name:` och PHP-filer i roten för `Plugin Name:` (prefererar `<repo>.php` och `index.php`).
- Notis efter lyckad install om den nyinstallerade komponenten saknar `Update URI`-header — då kan GitUp inte auto-uppdatera den senare utan en manuell header-fix.
- Härdning: capability-gating (`install_plugins`/`install_themes`), respekt för `DISALLOW_FILE_MODS`, nonce binder repo-URL + tagg + typ, host-låst till `github.com`.
- Rate-limit-meddelanden separerade från auth-fel i UI:t.
- 69 nya regressionstester (110/110 gröna).

### 2026.05.08.01
- Underhållsrelease utan funktionella ändringar: tagit bort lokal IDE-config (`config.codekit3`) ur repot och uppdaterat `.gitignore`.

### 2026.03.24.01
- Skarp release efter verifierad WordPress-runda för publikt pluginrepo, privat pluginrepo, publikt tema och taggar med specialtecken.
- Förbättrad UI för releaseval med färgkodade knappar och extra bekräftelse vid nedgradering.
- Utökad regressionssvit för manuella installförberedelser, update checks, info-popups, HTTP-hooks och plugin-/theme-upgrader-hooks.

### 2026.03.23.02-beta
- Förbättrad dokumentation i README kring GitHub-URL:er, prereleases, manuella installationer, tokenstatus och teststrategi.
- Gjort TODO-listan mer överskådlig genom att flytta avklarade delar till en kort historik och lyfta fram kvarvarande fokusområden.
- Utökat regressionssviten med tester för admin-status, Site Health och fler release-/cache-scenarier.

### 2026.03.23.01
- Stabiliserat plugin- och temauppdateringar mot GitHub med säkrare repo-/URL-hantering och server-side releasevalidering.
- Fixat regressionsbuggar vid uppdatering av aktivt tema, inklusive korrekt temarot, destination och stylesheet-hantering i upgraderflödet.
- Lagt till en körbar regressionssvit för versionslogik, releasehämtning/cache och känsliga theme-upgrader-hooks.
- Renodlat Site Health-logiken och samlat debug-loggning runt tydligare hjälpare.

### 2026.03.16.01
- Bytt pluginidentitet fullt ut till GitUp, inklusive pluginmapp, textdomän och interna `gitup_*`-identifierare.
- Rensat bort kvarvarande `rg*`-rester i kod, språkfiler och dokumentation.
- Förenklat uppdateringskärnan genom att ta bort legacy-alias och dubbla wrapper-funktioner.


### 2025.09.18.01
- Full release (ej beta).
- Förbättrad UI på inställningssidan: verktygsknappar grupperade under en egen sektion för bättre översikt.
- Debug-logik uppdaterad: färre API-anrop, extra loggning för tokenstatus och fel vid hämtning.
- Förbättrad logik för privata/publika repos: visar korrekt "Private repo / 404" endast för privata när token saknas eller är ogiltig, publika repos fungerar som förväntat.
- Alla inline-strängar (PHP och JavaScript) översatta och wrappade för översättningsstöd.

### 2025.09.17.01-beta
- Added support for theme releases in options page (now shows dropdown, latest release, and release notes like plugins).
- Unified release notes handling (consistent across plugins, themes, update-core).
- Improved button labeling in options page (now shows Update, Downgrade, Reinstall depending on selection).
- Added CSS classes (`update`, `downgrade`, `reinstall`) to buttons and rows for easier styling.
- Added left border highlight on rows based on update type.
- Improved details row layout: summary and release notes now in two columns.
- Fixed handling of missing releases: shows clearer messages.
- Various JS improvements for version dropdowns (logs, comparisons, live label updates).

### 2025.09.16.02-beta
- Added cache clearing button in admin to manually flush GitHub API cache (fully implemented and tested).

### 2025.09.16.01-beta
- Förbättringar av UI för options-sidan (ikon, tabbar, mobilvänlighet).
- Mindre justeringar av tabellutseende (randiga rader, highlight för uppdateringar).
- Lagt till debug-läge (kan stänga av loggning via admin).
- Flyttat CSS och JS till externa filer i assets/.
- Token-expiration hanteras och visas i admin.
- Optimized SCSS (variables, striped rows, has-update styling).
- Improved table layout (better responsiveness, icons for latest/installed versions).
- UI polish: integrated SVG icon into options page header.

### 2025.09.15.02-beta
- Ny Site Health-integration: visar tokenstatus och varningar om token inte verifierats på 30 dagar.
- Datumformat för token-verifiering lokaliserat med WordPress `date_i18n()`.
- Lagt till debug-mode-inställning för att slå av/på loggning från admin.
- Ikon tillagd för tillägget (både i pluginlistan och adminmenyn).
- Settings-länk nu synlig på pluginsidan för snabb åtkomst.

### 2025.09.15.01-beta
- E-postmeddelandet vid ogiltig token inkluderar nu sidans titel för tydligare kontext.
- Lagt till klickbar länk i e-postmeddelandet som leder direkt till Tools → GitHub Updates.

### 2025.09.12.04-beta
- Förberett språkstöd: lagt till `load_plugin_textdomain()` och fallback för att säkerställa att översättningar laddas korrekt.
- Alla UI-strängar på options-sidan är wrappade med textdomänen `gitup`.
- Lagt till extra loggning i plugin-uppdateringslogiken: visar när UpdateURI saknas, inte är GitHub eller ingen release hittas.
- Normaliserad versionsjämförelse även för plugins (tar bort `v` vid jämförelse).
- Mindre UI-fix: justerat tabellutseende för bättre responsivitet på små skärmar.

### 2025.09.12.03-beta
- Flyttade inställningssidan till **Verktyg → GitHub-uppdateringar** för mer logisk placering.
- Förbättrad logik för tema-uppdateringar: stöd för både `UpdateURI` och `ThemeURI`, samt normalisering av versionstaggar (tar bort `v`).
- Visar nu "senast verifierad" och "token uppdaterades" under tokenfältet.
- E-postnotis till admin när token blir ogiltig (max en gång per dygn).
- Röd admin-notis med länk när token ogiltig, döljs efter att ny token sparats tills verifiering.
- Utförligare kommentarer i koden och förbättrad README.

## Licens

MIT – se [LICENSE](LICENSE)

## Release Guide

För att göra en release, följ dessa steg:

1. Uppdatera versionsnumret i pluginets huvudfil (`index.php`) och i `README.md` under versionstaggen.
2. Commit:a ändringarna med ett beskrivande meddelande, t.ex. "Bump version to x.y.z".
3. Skapa en Git-tag med versionsnumret, t.ex. `git tag -a x.y.z -m "Release x.y.z"`.
4. Pusha både commit och tag till GitHub: `git push origin main --tags`.
5. Gå till GitHub och skapa en ny release baserad på taggen, fyll i release notes.
6. Verifiera att releasen syns korrekt i pluginets inställningssida och att uppdateringar fungerar som förväntat.
7. Testa eventuella ändringar i UI och funktionalitet, samt kontrollera loggar vid behov.
