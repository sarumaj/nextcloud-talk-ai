# AI in Talk: short guides

Deutsch weiter unten · Polski poniżej

## English

Switch the bot on in a conversation (settings → Bots). Alone with it, it answers every
message; with others, when you name it (`@Claude …`) or reply to it. `@Claude help`
lists what it can do here.

- **While it works**: a slow answer shows a status message that lists what it does and
  why, a line per step ("I read the timetable to find the exam dates"); the answer then
  takes its place.
- **Questions and files**: share a PDF, a Word, Excel or PowerPoint file or a photo
  and ask about it. Long files: it reads the parts that fit your question and says which.
- **Searching your files** (where Findling is installed): "which letter mentioned the
  deductible?" finds it by its contents, scans included, and reads it.
- **Files it writes**: "a packing list as PDF", "a budget as Excel".
- **Bigger documents**: "the minutes on this template as .docx", "an Excel file with
  monthly sums as formulas and a chart from this CSV", "add a chapter on costs to this
  report". It takes a few minutes; a status message shows the progress, a preview comes
  before delivery (answer "ok" or with a correction), "stop" cancels. The file appears
  in the chat and in your document folder (**Talk-AI** unless the administrator chose a
  different one); "again, but shorter" repeats it with changes.
- **Images**: "a flowchart of how we order supplies", "an invitation to the summer party,
  A5", "label the parts on this photo". Drawn with code, the same way as bigger documents;
  PNG by default, SVG to edit or scale. It does not make photos or pictures of real people.
- **Maths and sciences**: step by step, exact; graphs and charts.
- **Exams**: share the official syllabus or give its link, then "a mock exam for maths",
  "57 of 80 marks: how many points?", "my points so far: what do I need for 1.5?", "a study
  plan until my exams". Tell it once your subjects and where the official papers are
  ("remember: Abitur Hessen 2027, LK Mathe, LK Englisch, the Erlass is at …").
- **Studies**: averages by your Prüfungsordnung, lab uncertainties, statistics with APA
  lines, deadlines in law.
- **Research and citations**: the web, Wikipedia, papers; "cite this in APA".
- **Calendar**: "add my exam on 12 November at 9:00"; it asks first, "undo" reverts it
  within a day.
- **Harvester** (where the administrator switched it on): "a Harvester recipe for the PDFs on
  this page", or share a `.harvester.json` and ask to check and save it: it becomes your
  template, and the file comes into the chat; in Harvester, *New job*, *Your templates*, *Use
  this template* makes the job, with your folder and account. "Why does my Harvester job fail?"
  reads its log and the picture of the failed step, and can have Harvester test the recipe, or
  try what a feed, mail or other job (or a proposed one, or a fix) would fetch (nothing is
  downloaded). A fix goes into the job only after your yes ("undo" reverts it within
  a day); it never sees your passwords.
- **Polls**: "make a poll: pizza or pasta?"
- **Voice messages**: it listens (when speech recognition is installed) and quotes what
  it understood. Its answer comes as text and, where the administrator has installed a voice,
  also as a voice message in the language of the answer (German, Polish or English); a long
  answer is read up to about a minute and a half, the rest is in the chat. Code, links, formulas
  and tables are not read out.
- **Calls**: in a conversation with the bot alone (no other person; other bots may be there),
  start a call and it joins after a moment and greets you; then just talk. It answers briefly,
  in your language (German, Polish or English). While it talks, any sound from you pauses it
  at once. When it is a question, it stops and answers that; after a cough, a "mhm" or an
  "okay" it goes on, about two seconds later. When you are still speaking as it begins, it
  waits for you. A short "Ja" or "Nein" is heard once it has stopped talking. A long question
  takes a few seconds ("one moment"). It is a voice only: no tile in the call. Hang up to end;
  it leaves by itself after the administrator's limit (30 minutes by default). Where the
  administrator has not set it up, the call rings unanswered as before. What you say goes to
  the AI as your questions do.
- **Which bot answers in a call**: with several of the app's bots in the conversation, begin
  with a bot's name and that one answers: "Gemini, wie wird das Wetter?" ("Hey Gemini, …"
  too). Everything else goes to the call's default bot, which also greets you: the main bot,
  or the first further bot when the main bot is not there, leaving out a bot that does not
  answer you. Only one of them speaks at a time. `/call` says which one is the default; a
  moderator changes it with `/call Gemini` (the bot's name) and goes back with
  `/call default`. In a group, "@Gemini /call" asks that bot; a mention of a person before
  "/call" is no command.
- **Shortcuts**: `/zusammenfassen` (summary), `/todo`, `/termin …`, `/protokoll`.
- **A new chat**: "new chat" (or `/new`) and it forgets what was said before, also its
  summary; the messages stay in the chat. In a group, only its moderators can.
- **Edited your question?** It answers the new version (within an hour); delete a
  question and its answer goes too.
- **Your preferences**: "remember that I cite in APA"; "forget my preferences".
- **Your data**: "delete my data" (everything, or the delivered documents).
- **Your own subscription** (where the administrator offers it): under **Personal settings → AI
  in Talk**, each AI has its own *Sign in*. Open the link it shows and sign in with the account
  of your subscription; for Gemini and Claude paste the code the page gives you back into the
  field and send it, for ChatGPT enter the code shown here on that page; the page then says
  "Signed in". For Mistral, paste an API key from your Mistral account instead. From then on the
  bot answers your questions with your subscription, and so do API keys bound to you; nobody
  else's questions use it. *Sign out* removes your sign-in from the server. Without one, the bot
  answers you as the administrator set it up, or asks you to sign in first.

## Deutsch

Schalte den Bot in einer Unterhaltung ein (Einstellungen → Bots). Allein mit ihm
antwortet er auf jede Nachricht, mit anderen, wenn du ihn nennst (`@Claude …`) oder
ihm antwortest. `@Claude hilfe` zeigt, was er hier kann.

- **Während er arbeitet**: Bei einer längeren Antwort zeigt eine Statusnachricht, was er
  tut und warum, eine Zeile pro Schritt („Ich lese den Stundenplan, um die Prüfungstermine
  zu finden“); danach tritt die Antwort an ihre Stelle.
- **Fragen und Dateien**: Teile eine PDF, Word-, Excel-, PowerPoint-Datei oder ein Foto
  und frag danach. Bei langen Dateien liest er die passenden Stellen und sagt, welche.
- **Deine Dateien durchsuchen** (wo Findling installiert ist): „welcher Brief erwähnte die
  Selbstbeteiligung?“ findet ihn nach seinem Inhalt, auch Scans, und liest ihn.
- **Dateien**: „eine Packliste als PDF“, „ein Budget als Excel“.
- **Größere Dokumente**: „das Protokoll auf dieser Vorlage als .docx“, „aus dieser CSV
  eine Excel-Datei mit Monatssummen als Formeln und Diagramm“, „ergänze im Bericht ein
  Kapitel zu den Kosten“. Das dauert ein paar Minuten; eine Statusnachricht zeigt den
  Fortschritt, vor der Auslieferung kommt eine Vorschau (antworte „passt“ oder mit einer
  Korrektur), „stop“ bricht ab. Die Datei erscheint im Chat und in deinem Ordner für
  Dokumente (**Talk-AI**, sofern die Administration keinen anderen gewählt hat); „nochmal,
  aber kürzer“ wiederholt den Auftrag mit Änderungen.
- **Mathe und Naturwissenschaften**: Schritt für Schritt, exakt gerechnet; Graphen.
- **Prüfungen**: teile den amtlichen Lehrplan oder nenne den Link, dann „eine Übungsklausur
  für Mathe“, „57 von 80 BE: wie viele Punkte?“, „meine Punkte bisher: was brauche ich für
  1,5?“, „ein Lernplan bis zu den Prüfungen“. Sag ihm einmal deine Fächer und wo die amtlichen
  Unterlagen sind („merk dir: Abitur Hessen 2027, LK Mathe, LK Englisch, der Erlass ist unter …“).
- **Studium**: Schnitt nach deiner Prüfungsordnung, Messunsicherheit im Praktikum,
  Statistik mit APA-Zeile, Fristen im Jura-Studium.
- **Recherche und Zitate**: Web, Wikipedia, Fachartikel; „zitiere das in APA“.
- **Kalender**: „trag meine Klausur am 12.11. um 9 Uhr ein“; er fragt vorher, „rückgängig“
  macht es innerhalb eines Tages rückgängig.
- **Harvester** (wo die Administration es eingeschaltet hat): „ein Harvester-Rezept für die PDFs
  auf dieser Seite“, oder teile eine `.harvester.json` und lass sie prüfen und speichern: Sie wird
  deine Vorlage, und die Datei kommt in den Chat; in Harvester macht *Neuer Job*, *Deine
  Vorlagen*, *Diese Vorlage verwenden* den Job, mit deinem Ordner und Konto. „Warum scheitert
  mein Harvester-Job?“ liest sein Protokoll und das Bild des gescheiterten Schritts und kann
  Harvester das Rezept testen oder ausprobieren lassen, was ein Feed-, Mail- oder anderer Job
  (auch ein vorgeschlagener oder eine Korrektur) holen würde (nichts wird heruntergeladen). Eine
  Korrektur kommt erst nach deinem Ja in den Job („rückgängig“ innerhalb eines Tages); deine
  Passwörter sieht er nie.
- **Umfragen**: „mach eine Umfrage: Pizza oder Pasta?“
- **Sprachnachrichten**: er hört zu (wenn Spracherkennung installiert ist) und zitiert,
  was er verstanden hat.
- **Kurzbefehle**: `/zusammenfassen`, `/todo`, `/termin …`, `/protokoll`.
- **Neuer Chat**: „neuer Chat“ (oder `/neu`), und es vergisst, was vorher gesagt wurde, auch
  die Zusammenfassung; die Nachrichten bleiben im Chat. In einer Gruppe nur deren Moderatoren.
- **Frage bearbeitet?** Er beantwortet die neue Fassung (innerhalb einer Stunde); löschst
  du eine Frage, verschwindet auch seine Antwort.
- **Vorlieben**: „merk dir, dass ich in APA zitiere“; „vergiss meine Vorlieben“.
- **Deine Daten**: „lösche meine Daten“ (alles, oder die gelieferten Dokumente).
- **Dein eigenes Abo** (wo die Administration es anbietet): Unter **Persönliche Einstellungen →
  KI in Talk** hat jede KI ihr eigenes *Anmelden*. Öffne den angezeigten Link und melde dich mit
  dem Konto deines Abos an; bei Gemini und Claude füge den Code, den die Seite dir zeigt, ins
  Feld ein und sende ihn, bei ChatGPT gib den hier gezeigten Code auf jener Seite ein; dann
  steht dort „Angemeldet“. Für Mistral füge stattdessen einen API-Schlüssel aus deinem
  Mistral-Konto ein. Ab dann beantwortet der Bot deine Fragen mit deinem Abo, ebenso an dich
  gebundene API-Schlüssel; Fragen anderer nutzen es nie. *Abmelden* entfernt deine Anmeldung vom
  Server. Ohne sie antwortet der Bot dir so, wie die Administration ihn eingerichtet hat, oder
  bittet dich, dich erst anzumelden.

## Polski

Włącz bota w rozmowie (ustawienia → Boty). Sam na sam odpowiada na każdą wiadomość,
w grupie, gdy go wymienisz (`@Claude …`) lub mu odpowiesz. `@Claude pomoc` pokazuje,
co tu potrafi.

- **Podczas pracy**: przy dłuższej odpowiedzi wiadomość statusu pokazuje, co robi i
  dlaczego, po jednym wierszu na krok („Czytam plan lekcji, żeby znaleźć terminy
  egzaminów”); potem zastępuje ją odpowiedź.
- **Pytania i pliki**: udostępnij PDF, plik Word, Excel, PowerPoint lub zdjęcie i zapytaj.
  W długich plikach czyta pasujące fragmenty i mówi, które.
- **Przeszukiwanie plików** (gdzie zainstalowano Findling): „który list wspominał o udziale
  własnym?” znajduje go po treści, także skany, i go czyta.
- **Pliki**: „lista rzeczy do spakowania jako PDF”, „budżet jako Excel”.
- **Większe dokumenty**: „protokół na tym szablonie jako .docx”, „z tego CSV plik Excel z
  sumami miesięcznymi jako formuły i wykresem”, „dodaj do raportu rozdział o kosztach”.
  Trwa to kilka minut; wiadomość statusu pokazuje postęp, przed dostarczeniem przychodzi
  podgląd (odpowiedz „ok” lub z poprawką), „stop” przerywa. Plik pojawia się na czacie i
  w twoim folderze na dokumenty (**Talk-AI**, chyba że administrator wybrał inny); „jeszcze
  raz, ale krócej” powtarza zlecenie ze zmianami.
- **Matematyka i nauki ścisłe**: krok po kroku, dokładnie; wykresy.
- **Egzaminy**: udostępnij urzędowy program albo podaj link, potem „próbny egzamin z
  matematyki”, „57 z 80 punktów: ile to w skali?”, „moje punkty dotąd: czego potrzebuję na
  1,5?”, „plan nauki do egzaminów”. Podaj raz przedmioty i gdzie są urzędowe dokumenty
  („zapamiętaj: Abitur Hesja 2027, LK matematyka, LK angielski, rozporządzenie jest pod …”).
- **Studia**: średnia według regulaminu studiów, niepewność pomiaru w laboratorium,
  statystyka z wierszem APA, terminy w prawie.
- **Wyszukiwanie i cytaty**: sieć, Wikipedia, artykuły; „zacytuj to w APA”.
- **Kalendarz**: „wpisz sprawdzian 12.11 o 9:00”; najpierw pyta, „cofnij” cofa to w ciągu doby.
- **Harvester** (gdzie administracja go włączyła): „przepis Harvestera na pliki PDF z tej
  strony” albo udostępnij `.harvester.json` i poproś o sprawdzenie i zapisanie: staje się twoim
  szablonem, a plik trafia na czat; w Harvesterze *Nowe zadanie*, *Twoje szablony*, *Użyj tego
  szablonu* tworzy zadanie, z twoim folderem i kontem. „Dlaczego moje zadanie Harvestera się nie
  udaje?” czyta jego dziennik i obraz nieudanego kroku i może zlecić Harvesterowi test przepisu
  albo próbę, co pobrałoby zadanie kanału, poczty lub innego źródła (także proponowane albo
  poprawka; nic nie jest pobierane). Poprawka trafia do zadania dopiero po twojej zgodzie
  („cofnij” w ciągu doby); nigdy nie widzi twoich haseł.
- **Ankiety**: „zrób ankietę: pizza czy makaron?”
- **Wiadomości głosowe**: słucha (jeśli jest rozpoznawanie mowy) i cytuje, co zrozumiał.
- **Skróty**: `/podsumuj`, `/zadania`, `/spotkanie …`, `/protokol`.
- **Nowy czat**: „nowy czat” (albo `/nowy`), a zapomina, co było wcześniej, także
  podsumowanie; wiadomości zostają w czacie. W grupie tylko jej moderatorzy.
- **Poprawione pytanie?** Odpowiada na nową wersję (w ciągu godziny); usunięcie pytania
  usuwa też odpowiedź.
- **Preferencje**: „zapamiętaj, że cytuję w APA”; „zapomnij moje preferencje”.
- **Twoje dane**: „usuń moje dane” (wszystko albo dostarczone dokumenty).
- **Twoja własna subskrypcja** (jeśli administrator ją udostępnia): w **Ustawieniach osobistych
  → AI w Talk** każda AI ma własne *Zaloguj się*. Otwórz pokazany link i zaloguj się kontem
  swojej subskrypcji; dla Gemini i Claude wklej kod ze strony do pola i wyślij go, dla ChatGPT
  wpisz pokazany tu kod na tamtej stronie; strona pokaże wtedy „Zalogowano”. Dla Mistrala wklej
  zamiast tego klucz API ze swojego konta Mistral. Od tej chwili bot odpowiada na twoje pytania
  z twojej subskrypcji, podobnie klucze API przypisane do ciebie; pytania innych osób nigdy z
  niej nie korzystają. *Wyloguj* usuwa logowanie z serwera. Bez niego bot odpowiada tak, jak
  skonfigurował go administrator, albo prosi, by najpierw się zalogować.
