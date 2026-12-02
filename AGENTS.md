# GitUp – projektinstruktioner
Läs `/Users/johan/Sites/AGENTS.md` och `/Users/johan/.codex/AGENTS.md` samt `_project/README.md`, `PROJEKTSTATUS.md`, `AGENTREGISTER.md`, aktuell roll och uppdrag före projektarbete.
Agentstruktur och tilläggsval är redan beslutade i `_project/AGENTSTRUKTUR-VAL.md`; fråga inte igen.
Projektledaren samordnar. Utvecklaren ensam ändrar projektkod. Granskare är läsande och skriver endast egna rapporter/kontrollunderlag i tilldelade mappar. Bevara andra agenters ändringar.
Använd Plugin Readiness och Release Manager för release. Kontrollera exakt kandidat och oberoende granskning före publicering. Inga live-/webbhotellsändringar ingår i aktuellt säkerhetsuppdrag.
Lokal samordning i `_project/` ska ignoreras av Git och hållas utanför distributionspaket. Ingen full historik skickas till nya roller.

## Tillgänglighet vid GitUp-releaser

Fråga inte automatiskt om en separat WCAG 2.2 AA-granskning vid varje GitUp-release. Detta är Johans projektspecifika val den 2026-12-02 och ersätter Release Managers generella erbjudandefråga för detta repo. En full WCAG-granskning genomförs när Johan beställer den; större ändringar av GitUps egna adminvyer ska behovsbedömas av kvalitetsgranskaren och ett konkret granskningsbehov ska redovisas.

Riktade tillgänglighetskontroller ingår fortsatt i ordinarie kvalitet för ändrat wp-admin-gränssnitt: semantik, etiketter/textalternativ, tangentbord, fokus, kontrast och fel-/statusmeddelanden där de berörs. Återanvänd Core-komponenter och kontrollera deras faktiska användning. Att GitUp främst används i wp-admin är inte ett undantag från tillgänglighetsarbetet. En liten metadata-, uppdaterings- eller ikonändring kräver däremot inte en full audit av hela gränssnittet.

Ändringen tar endast bort den återkommande erbjudandefrågan. Obligatoriska kvalitets-, säkerhets- och releasekontroller gäller fortsatt. Ange full WCAG-granskning som ej genomförd när den inte har utförts; påstå inte ett WCAG-PASS utifrån en riktad kontroll.
