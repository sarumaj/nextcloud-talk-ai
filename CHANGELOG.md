# Changelog

<!-- markdownlint-disable MD013 -->

## Unreleased

## 1.8.2 - 2026-12-30

### Fixed

- **login:** hand Claude's sign-in code in apart from its Enter and press Enter on a refused code

## 1.8.1 - 2026-12-29

### Fixed

- **personal sign-in:** Claude's sign-in stayed at "starting": Claude Code 2.1.358 places each word of
  its screen by a cursor move, with no space between, so "Paste code here" was never recognised. A
  move along the line now reads as a blank.

## 1.8.0 - 2026-12-26

### Added

- **calls:** in a conversation with several of the app's bots, the bot named at the start of what
  the caller says answers it ("Gemini, …", case and accents aside, a near miss of Whisper's when a
  comma or the like, or nothing, follows the name); everything else goes to the call bot, the
  default (the main bot, else the first further bot, or the one chosen with `/call`). Only bots
  enabled in the conversation that answer the caller can be addressed; one answer at a time. Before,
  the call bot answered everything, also what was said to another bot.

## 1.7.1 - 2026-12-26

### Fixed

- **stop:** the emergency stop for everyone (`occ talk_ai:stop all`, "The bot answers" off) wrote the app
  config `enabled`, which is Nextcloud's own switch for the app: it disabled the whole app, its
  admin page, API and occ commands too, so `occ talk_ai:start all` could not undo it. The bot's
  switch is now `bot_enabled`. A server stopped that way needs `occ app:enable talk_ai` once.

## 1.7.0 - 2026-12-25

### Added

- **api:** an OpenAI-compatible API for other apps (`/index.php/apps/talk_ai/v1`: `GET /models`,
  `POST /chat/completions`, streamed or not), off by default (`openai_api`): the bot, each
  further bot and each engine as a model, whatever provider is behind it. Keys per client app
  with `occ talk_ai:api-key` (allowed models, requests per minute, per day and at once, optionally
  a Nextcloud user), stored as an HMAC; JSON answers (`response_format` `json_object` and
  `json_schema`) natively where the engine has structured output, else asked for, checked against
  the schema and asked for once more; keep-alive comments while a streamed answer waits; requests,
  failures and time per key and model in the metrics. No tool calls. The switch and the keys
  are also on the administration page (create with the key shown once and a copy button, models
  and limits edited in place, revoke); the emergency stop (`occ talk_ai:stop all`) makes the API
  answer 503 until the bot is started again.

- **engines:** people's own sign-ins to a CLI engine, Antigravity first: each person
  signs in with their own Google account under Personal settings → AI in Talk (the CLI's sign-in
  run in a home of their own, the URL shown, the code pasted back, then "Signed in as …"), and
  from then on their questions and the API keys bound to them run on it; *Sign out* removes it.
  Off unless offered (`personal_login_<engine>`); whether someone without one gets the shared
  login is set per engine, for Talk (`personal_fallback_<engine>`, yes) and for bound keys
  (`personal_fallback_api_<engine>`, no). `occ talk_ai:personal-login` lists and removes them; a
  deleted user's homes go with them, and so do the API keys bound to them. Every CLI engine
  has one: `claude-cli` (`claude setup-token`, its year-long token kept and given to Claude
  Code), `codex-cli` (`codex login --device-auth`: a link and a one-time code) and `vibe-cli` (a
  Mistral API key pasted on the page).

### Changed

- **engines:** `claude-cli` gets the system prompt as a file (`--system-prompt-file`) wherever its
  version takes one, not as an argument the process list shows; a fallback chain no longer hands
  a question to the next engine once the first one has streamed text of its answer.

## 1.6.0 - 2026-12-21

### Added

- **engines:** `codex-cli`: OpenAI / ChatGPT with a ChatGPT subscription, through OpenAI Codex CLI
  (`codex`) on the server, as `claude-cli`, `antigravity-cli` and `vibe-cli` are for Claude,
  Gemini and Mistral: its own home with `.codex/auth.json` (`codex login --device-auth`), updates
  and analytics off, `codex exec --json --ephemeral --skip-git-repo-check --sandbox read-only -`
  with shell, multi-agent, plugins and apps disabled, tools and structured answers by
  `TextProtocol`, `--effort` mapped to `model_reasoning_effort`, and optional web search. It takes
  text alone (images and documents are named, not shown).

## 1.5.0 - 2026-12-21

### Added

- **engines:** `vibe-cli`: Mistral with a Mistral subscription, through Mistral Vibe (`vibe`) on
  the server, as `claude-cli` and `antigravity-cli` are for Claude and Gemini: its own home with
  its OIDC sign-in (or `.vibe/.env`), updater and telemetry off, every built-in tool denied in a
  temporary workspace config (`--trust`, `--approval-policy ask`, `--disabled-tools '*'`,
  `--max-turns 1`), tools and structured answers by `TextProtocol`, token usage and cost from
  `export.json`, and the session journal deleted after each run. `--effort` maps to `--thinking`
  and `--max-budget-usd` to `--max-price`. It takes text alone (images and documents are named,
  not shown).

## 1.4.6 - 2026-12-19

### Fixed

- **calls:** the bot is heard and hears again with Nextcloud AIO's Talk (aio-talk) of
  2026-12-17 on: its Janus (1.4.6 on) refuses an SDP with a DTLS fingerprint other than SHA-256
  or SHA-1, which the bot's WebRTC library (aiortc) added, and the signaling server answered the
  bot's offer with "processing_failed". The bot now sends the SHA-256 fingerprint alone.

## 1.4.5 - 2026-12-16

### Fixed

- **documents:** a folder chosen for documents inside `Talk-AI` (as `Talk-AI/Dokumente`) no
  longer gets its name twice or more when the model names a folder in it, through create,
  delivery and "again" alike (1.4.4 made `Talk-AI/Dokumente/Dokumente/…`). `./Talk-AI/…` and
  `Talk-AI//…` are moved too. A target in a folder the person made in `Talk-AI` (as
  `Talk-AI/Archiv`, also `Talk-AI/Archiv/Rechnungen`) is used as asked; a date-shaped one
  (YYYY-MM-DD, as `Talk-AI/2026-12-16`) always goes into the configured folder, even if it exists.
- **docs:** the user guide names the document folder as the administrator's choice, by
  default **Talk-AI**.

## 1.4.4 - 2026-12-16

### Fixed

- **documents:** with the folder for documents moved (as `System/Talk-AI`), `create_document`
  no longer tells the model `Talk-AI/<date>`, which it then named and so made `Talk-AI` again
  at the top of people's files: the tool names the configured folder, and a target folder in
  `Talk-AI` (from paths in older chats) goes into the configured folder, in `create_document` as
  in the sandbox's `deliver_file`.

## 1.4.3 - 2026-12-15

### Fixed

- **calls:** a short request for another language said in the call's own language switches
  ("Sprich Englisch", "Bitte Englisch", "Nein, Englisch!", "Speak German", "Switch to German",
  "Przejdź na angielski"), and so does a longer one that begins with a request ("Antworte bitte
  auf Englisch"). A question's verb ("Sprichst du Englisch") does not, nor a name with a
  negation after it ("Deutsch nicht", "English, no thanks"); a negation set apart by a period
  is a correction ("No. English!"). A subtitle credit followed by "Tschüs", "Ciao", "Goodbye",
  "Bis bald" or "See you next time" is an invention.
- **calls:** a negation after a language's name blocks only that name, so a contrast or a
  reason still switches ("Deutsch, nicht Englisch!", "English, not German.", "Sprich Englisch,
  sie versteht kein Deutsch."); "speak", "sprich" and "mów" ask for a language only at the
  start, "to" only after "switch", "back", "change" or "go", Polish "na" only at the start or
  after "przejdź", so statements keep it ("We speak Polish.", "Talk to German people.", "Na
  Englisch natürlich.", "Idę na angielski"); hesitation dots between a negation and the name
  ("Nicht... auf Englisch!") no longer let it through.
- **calls:** a longer request with "to" switches like a short one ("Switch to German, please.",
  which Whisper writes "Twitch to German, please.", "Change to German, please.", "Go back to
  German"), and so does "bitte", "mal" or "doch" between "sprich" and the name ("Sprich bitte
  Englisch, sie versteht kein Deutsch.", "Sprich mal Englisch."). Also "Przełącz (się) na
  angielski", "Bitte Englisch sprechen", "Wechsel zu Englisch", and a request followed by
  another clause with a degree word ("Sprich Englisch, nicht so schnell.").
- **calls:** none of these switch the call's language any more: a statement that begins with
  "back", "go", "change" or "twitch" ("Back then I learned it in German.", "Twitch streams in
  German."), a request taken back ("Sprich Englisch, nein, lieber nicht.", "Switch to German,
  but not now"), "to", "zu" or Polish "na" with a noun after the name ("Change to German
  food", "Wechsel zu Englisch Leistungskurs", "Przełącz na niemiecki kanał"), and "go",
  "back", "twitch", "zurück" or "wróć" before the name with anything but polite words or
  thanks after it ("Go to German, then lunch", "Back to German, we had a test today"). "Zmień
  na angielski, proszę", "Zurück zu Englisch, bitte", "Switch back to German, it is easier" and
  "Switch to German instead" do switch; "Change to German language books" does not.

## 1.4.2 - 2026-12-15

### Fixed

- **calls:** a question right after the person's own "mhm" or cough over the answer (while
  that sound was still being judged) no longer stopped the answer, a regression in 1.4.1; it
  goes on from that sound now. Whisper failing on what was said over the bot no longer loses
  the question (it is logged and written down again), and Whisper failing on a whole question
  is said to have failed.
- **calls:** subtitle credits are taken as Whisper's inventions only when they are all that
  was heard (also "Untertitelung des ZDF, 2020", "Copyright WDR 2021", "SWR 2020"), never a
  question with "?" ("Untertitel von Netflix, wie schalte ich die ein?"). A short utterance
  changes the call's language only when it names one ("Auf Deutsch"); "Okay, stop" no longer
  switches a German call to English. Sentences are not split at "z.B.", "m.in." or "3.
  Oktober"; "C♯" and "♀" are said, "⏰" not; an answer of only emoji says it failed; the count
  of short sounds since the last log line is logged when the person leaves.
- **calls:** a question right after another person's "mhm" over the answer stops it again (also
  a regression in 1.4.1). After Whisper failed on what was said over the bot, a "mhm" or the
  bot's own words are no longer asked. A short "Nicht auf Englisch!" or "Kannst du Englisch?"
  no longer switches the language; "English, please" does. A broadcaster alone ("ARD und ZDF")
  is an answer, not a credit; "Untertitelung aufgrund der Amara.org-Community" and "Napisy
  stworzone przez …" are credits again. Card suits are said; the echo level in the log stops at
  40 dB.
- **calls:** an answer the bot waited to say (someone was speaking as it came) is no longer
  dropped by a question that follows a third person's cough. Short requests for another
  language that Whisper also heard in it switch again ("Speak English", "Sprich Deutsch!",
  "No, in English!"). A thanks after a hesitation ("... Danke.") is answered again; a credit
  followed by "Tschüss" or "Bis zum nächsten Mal" is an invention.

## 1.4.1 - 2026-12-14

### Fixed

- **calls:** a question asked over an answer stops that answer and only that one: not a newer
  answer that began while it was judged (the one to the person's earlier question, or to
  someone else), and also when a newer saying ("one moment") was already queued behind it.
- **calls:** the bot's own words heard back are one stretch of what it said; a question with
  "?" is the person's ("Since 1990?", "Fährt der Zug um zehn?" are answered), unless it is
  the end of the bot's own question. More listener sounds let it go on, also said twice ("ach
  so", "alles klar", "stimmt", "na ja", "okej", "no tak", "dobra", "jasne", "I see", "got
  it"); asked with "?" they are questions. A bare "Danke." or "Thank you." after an answer is
  answered again, and is only a breath while the bot talks.
- **calls:** the echo level is learnt only while nobody holds the bot, and the guard's line
  also stays 6 dB over the loudest tenth of the echo; the `said …` line names each person's
  echo. A question that stopped the bot is written down again with its language found (and
  kept as first written when that comes back empty).
- **calls:** when a person's audio stops while they hold the bot (a stalled connection), it
  goes on after 1.5 s (`went on: no audio …`).
- **calls:** the bot waits for a person who is still speaking when it begins to talk, and says
  "one moment" only when nobody speaks; their words are asked after the answer, which is not
  dropped for them. A short "Ja", "Nein", "Tak" or "Yes" (a quarter of a second) is heard
  while the bot is quiet, no longer dropped as noise. Nothing is said after the goodbye at the
  time limit, and the bot leaves on time when its line plays nothing any more. The same words
  from a person's two devices are asked once. A question shorter than four words no longer
  changes the call's language. The bot's own question in the middle of a part, heard back, is
  its echo; words Whisper repeats count once. Ticks go on until the answer's first words
  play, a question still asked when the call ends is not waited for, and a setting that is no
  number (or `CALL_PULSE_SECONDS=0`) no longer breaks the call.
- **calls:** an answer with a part Piper cannot voice ("---", "…", "—" at its end) stopped the
  bot from answering for the rest of the call, and in the goodbye from leaving at the time
  limit: such parts are left out or skipped (logged), and a question that fails in any other
  way is said to have failed and the next one answered. Emoji are not read out, and sentences
  are not split at "z. B." or "e.g.".
- **calls:** a person who goes on talking after the bot waited for them keeps the answer they
  have not heard (also across a cut after 30 s of speech); a short "Ja" over the last moment of
  the bot's own question is heard. Whisper's subtitle credits are recognised anywhere in a
  short transcript, and a question that begins with "Napisy" or "Copyright" is asked; a short
  noise written as "you" is no question; a question heard during the goodbye is not asked; a
  short request for another language that Whisper is sure of changes it. Settings that are no
  finite number take their default; `CALL_MAX_MINUTES` is at least 1 and
  `CALL_ALONE_SECONDS` at least 5.
- **calls:** "@Ben could you /call the plumber?" is for Ben: `/call` after a mention is a
  command only when the mention names one of the app's bots in the conversation.

## 1.4.0 - 2026-12-14

### Added

- **calls:** `/call <name>` lets a moderator choose which of the app's bots answers calls in a
  conversation (`/call default` goes back, `/call` says which one it is). The OCS API's `ask`
  takes `bot`, a further bot to answer as.

### Fixed

- **calls:** the bot's answers in a call were cut off by any sound: a cough, a click, a "mhm"
  or its own voice coming back through the person's speakers stopped the rest of the answer.
  A sound now pauses it, for a second at most once the sound ends, and only a question stops
  it; anything else (noise, "mhm", its own words, Whisper's inventions) lets it go on, as does
  a sound that is not `CALL_BARGE_IN_MS` (400 ms) of speech in a row within 1.5 s. While it
  plays, audio below the level its own voice comes back at (learnt per person;
  `CALL_ECHO_DB`, 15 dB, until then) is its echo. The
  next sentences are made while one plays, a late audio track skips ahead instead of sending
  a burst, and the log names each stop, each answer's parts, gaps, lateness and echo.
- **calls:** a conversation with only a further bot (no main bot) rang unanswered, and a
  further bot's limits to people and groups were not applied to calls. One bot now takes a
  call: the main bot, else the first enabled further bot the person may use; the questions go
  to that bot's engine. Why the bot does not join is logged at info level.

## 1.3.0 - 2026-12-07

### Added

- **admin:** further bots can be added, edited (name, engine, model, fallback chain, allowed users
  and groups, plus the bot's engine settings) and removed directly in **Administration settings →
  AI in Talk → Further bots**, alongside `occ talk_ai:bot`.

## 1.2.1 - 2026-12-07

### Fixed

- **voice:** the image's build installs its Debian packages without trying debconf's interactive
  front ends first (`DEBIAN_FRONTEND=noninteractive` as a build argument), which logged a
  failure for each.

## 1.2.0 - 2026-12-05

### Added

- **engines:** `antigravity-cli`: Gemini with an Antigravity subscription, through Google's
  Antigravity CLI (`agy`) on the server, as `claude-cli` is for Claude: its own home with the
  sign-in, its own actions denied, the bot's tools over the MCP bridge, the conversation
  deleted after each run. It takes text alone (images and documents are named, not shown).
  `--effort` sets its reasoning effort.
- **bots:** further bots beside the bot, each a bot of its own in Talk with its own name,
  engine, model and fallback, and optionally the people and groups it answers alone (a
  subscription is one person's): *Claude* and *Gemini* side by side. `occ talk_ai:bot` adds,
  changes and removes them; `occ talk_ai:check` lists them. In a conversation with several,
  the one named or replied to answers, and an edited question goes to the bot that answered.

### Fixed

- **engines:** a command line tool that prints its help to stderr had its flags cut off.

### Dependencies

- update all non-major dependencies

## 1.1.0 - 2026-11-29

### Added

- **voice:** in a call, the bot plays a short soft tone as soon as the person stops speaking
  (the question is taken), and after its "one moment" a quieter tick every 2.5 seconds until the
  answer comes (`CALL_PULSE_SECONDS`; `CALL_CUES=0` turns them off). The log names, per
  question, how long writing it down, answering and the first word took.

### Changed

- **voice:** the bot speaks an answer sentence by sentence, the first heard while the rest is
  made; speaking over it stops the rest. Its "one moment" comes three seconds after the person
  stopped speaking, counting the time Whisper takes, not only the AI's.

## 1.0.0 - 2026-11-29

### Removed

- **engines:** Gemini CLI (`gemini-cli`) is no longer an engine. Google stopped serving it to
  personal subscriptions on 2026-06-18, and its successor, Antigravity CLI, keeps its sign-in in a
  desktop keyring and forbids driving it from other software. Gemini answers through the engine
  `gemini` with an API key. A server that had chosen `gemini-cli` says it is not set up until
  another engine is chosen; it drops out of a fallback chain by itself.

## 0.19.0 - 2026-11-28

### Added

- **voice:** the bot answers calls: a person alone with it in a conversation starts a call, and
  the External App talk_ai_voice joins through Talk's high-performance backend (an internal
  client: its internal secret, `call_internal_secret`), writes down what is said with Whisper on
  the CPU, asks the new scenario `call` as the person and speaks the answer with Piper; speaking
  stops it (setting `voice_calls`, on by default; `tests/voice/call_e2e.py` runs a whole call)

## 0.18.0 - 2026-11-23

### Added

- **voice:** a voice message is also answered by voice, beside the text answer: through
  Nextcloud's text-to-speech, in the language of the answer, without code, links, formulas and
  citation marks, up to about a minute and a half (setting `voice_replies`, on by default; the
  health check shows the provider)
- **voice:** the External App talk_ai_voice, a text-to-speech provider with Piper on the CPU
  (German, Polish and English voices in the image, MP3), its image built and tested in CI and
  published with each release (`talk-ai-voice-exapp`)

## 0.17.1 - 2026-11-16

### Fixed

- **psalm:** the findings Psalm 7 reports under PHP 8.5 (#6)

## 0.17.0 - 2026-11-09

### Added

- CI checks the app on a real Nextcloud 32 and 35 with PostgreSQL (the shared action
  `nextcloud-app-server`): installed over the app store's release and upgraded, its background jobs
  run, then what the administrator and other apps get (`tests/server/check.sh`): the bot registered
  with Talk once, the administration page, the OCS status, the metrics behind their token and the
  `occ` commands.

## 0.16.0 - 2026-11-05

### Added

- Monitoring of the AI connection, the same for every engine and subscription: the app keeps per
  engine its last answer and its last error, and `occ talk_ai:metrics` (or the route
  `/apps/talk_ai/metrics` with a bearer token) gives them to Prometheus, with whether the engine
  is signed in and the day its sign-in or key runs out (a new engine setting). `--probe` asks
  each engine a short question first, `--probe-stale` only those failing or silent for a day.
  See the administrator's guide, "Monitoring".

## 0.15.0 - 2026-11-05

### Added

- The bot searches inside the person's files where Findling is installed (`search_files`): by
  words and meaning, scans included, with the passage that matched, only files the person may
  open, and in a conversation with others only after their yes; `read_file` then reads the
  matching ones. Without Findling, files are found by their names as before.

## 0.14.1 - 2026-11-05

### Fixed

- The administration page's settings are saved: its Save threw before it sent anything (the AI
  connection's box shares the house styles' look, and was read as a house style), and the page
  said nothing.

### Changed

- The administration page saves each change as it is made, as Nextcloud's own settings do (a
  box or choice at once, a text a second after the typing stops), and says in a line kept at the
  window's bottom whether it was saved or why not; there is no Save button any more. The
  browser asks before the page is left with a change not yet saved.

## 0.14.0 - 2026-11-04

### Added

- **Harvester** (the External App, through AppAPI as the asking person; setting `harvester`, off
  by default, and the feature `harvester` per group): the bot writes a recipe from a description
  (the recipe format described to the model), has Harvester check it and hands a refused one
  back with Harvester's problems to fix, saves an accepted one as the person's template and posts
  its `.harvester.json` into the chat with a link to Harvester's page; checks and saves a shared
  `.harvester.json`; lists, shows and (after a yes) deletes templates. It diagnoses the person's
  Harvester jobs: their state, a job's log, the picture of its browser at the failed step (as an
  image), its recipe file, and a test of its recipe (nothing downloaded); a fixed recipe goes into
  the job only after the person's yes, keeping its folder, schedule, tags and account. No account,
  password or session reaches the model; it never makes or runs a job. A saved template and an
  applied fix can be undone for 24 hours. The health check shows Harvester.
- **Harvester**: the `harvester_job` action `try` has Harvester try a job's listing once (its
  *Try the address*, for every source but a website's; nothing downloaded): a saved job, a
  proposed recipe file (checked first) or a fix of a job, without an account field; the model
  gets the outcome or error with its hint, the counts, ten files and the source's notes.

## 0.13.1 - 2026-11-03

### Changed

- Releases are not published on the app store until the app is registered there.

### Fixed

- A failed tool-calling probe is repeated after a quarter of an hour, not a day: one that failed
  with the AI connection (a command line tool signed out) kept documents, the calendar and
  calculations off for a day after the connection was back.
- The administration's capability "Thinking" (the model's extended thinking) has a text of its
  own, "Extended thinking": in German and Polish it showed the bot's status "Denke nach" and
  "Myślę".

## 0.13.0 - 2026-11-03

### Added

- German and Polish for the administration's AI connection, fallback chain, scenarios, limits
  and use per day (82 texts that were shown in English).
- A test that every translated text is in every translation, and that each language's `.js`
  and `.json` agree.
- Development: Nextcloud's coding standard (php-cs-fixer, `composer cs:check`, `cs:fix`) and
  Psalm (`composer psalm`, with a baseline), both in CI, as is markdownlint; `.editorconfig`,
  `renovate.json`, `AGENTS.md` and `SECURITY.md`.

### Changed

- Releases through the shared action `nextcloud-app-release` of `dawid/ci-actions`: the release's
  text is the version's section of this changelog, and a tag without one fails.
- `appinfo/info.xml` requires PHP 8.2, as `composer.json` does (it said 8.1).
- The PHP formatted by Nextcloud's coding standard.
- CI runs on every `renovate/` branch.

## 0.12.1 - 2026-10-31

### Fixed

- With a watcher around Claude Code that passes on only whole messages (the homelab's
  sandbox), the tokens of an answer were counted as 0: they now come from the messages.
- Nextcloud's chat tasks with a history of plain texts (as AI-Hub took them) lost their
  history: plain texts are read as the person's and the assistant's turns in turn.

## 0.12.0 - 2026-10-31

### Removed

- **AI-Hub.** The app connects to the AI itself (below); AI-Hub is no longer needed. Choose an
  engine after the update and enter its key again: docs/admin.md, "Migrating from AI-Hub".

### Changed

- **The app runs its own AI loop** (`lib/Ai/`): `Hub` and `Loop` run the tools, and the model is
  asked through an `Engine`. Tool calls are no longer limited to eight per question: an answer
  may make 20, a document job its whole budget (`document_max_tools`) in one run instead of
  segments, and several calls in one reply all run. A busy provider is asked the same turn
  again, so no tool runs twice. Page images come back with the render's result, without an extra
  turn to look. Token use comes from the provider where it reports it, else estimated as before.
- The question's context goes with the question, never into the system prompt.
- The chat's rolling memory is written by the AI layer (`Hub::fold`).
- The prompts say what is true now: several tool calls in one reply all run, and page images
  come with the render's result (the document job's prompt still spoke of seven calls a turn).

### Added

- **Anthropic's API as an engine** (`ai_engine` = `anthropic`): native tool calls, up to 20
  images, PDFs sent as they are, prompt caching with the cached tokens reported, web search,
  structured answers, thinking, streaming, and the model list from the API.
- **OpenAI-compatible servers** (`openai`: OpenAI, OpenRouter, DeepSeek, Mistral, Groq,
  Ollama, vLLM, LM Studio) and **Gemini** (`gemini`) as engines, with tools, images,
  structured answers, streaming and usage; switches for servers that claim more than they do.
- **Claude Code and Gemini CLI** on the server as engines (`claude-cli`, `gemini-cli`), for a
  subscription instead of an API key. Claude Code makes real tool calls: the question's tools
  are an MCP server of the app's that hands each call back over a private socket, so the
  tools run in the app's loop with the asking person's rights. Images, PDFs, search,
  structured answers, streaming, usage and cost. Every flag is checked against `--help` first.
  In a sandbox that lets the CLI start no other program, MCP is switched off and tools go as
  text; Gemini's no-tools policy is a file of the app, so a sandbox can grant just that folder.
- **Nextcloud's own AI as an engine** (`taskprocessing`), and the app's engine as a
  **TaskProcessing provider** for Nextcloud's Assistant, Mail and Talk (`ai_provider`, off by
  default): text, chat, chat with tools, summaries and headlines.
- **The AI connection on the settings page and in occ**: engine, key (encrypted, shown only as
  set), model from the provider's list, features, a connection test and a tool-calling probe,
  a fallback chain, per-scenario engine, model and instructions, and the use per day and
  engine (`talk_ai_ai_daily`, numbers only). `occ talk_ai:engine` (key from stdin, for
  Ansible), `occ talk_ai:models`, `occ talk_ai:ask`; `occ talk_ai:check` reports it all.
- **Limits**: questions per person and minute, questions at once on the server (slots in
  `talk_ai_ai_slots`, a crashed worker's slot runs out), tool calls per answer, images per
  question, the size of a tool's result; access for everyone or groups.
- **An OCS API** (`/ocs/v2.php/apps/talk_ai/api/v1/`: `status`, `ask`, `result/{id}`, `forget`)
  with tickets for clients that must not wait, remembered conversations, and a conversation
  saved to Files as Markdown with a summary (docs/developer.md).

## 0.11.0 - 2026-10-28

### Removed

- **The bot in Matrix.** The Matrix homeserver and its adapter are gone, so the bot answers
  in Talk only. The OCS API `/ocs/v2.php/apps/talk_ai/api/v1/matrix/…` (`MatrixController`),
  the Matrix rooms in `Conversation` (`lib/Matrix/`, tokens `mx-…`), `share_file`'s posting
  into a Matrix room and the retention of Matrix messages in `CleanTraces` are removed.
- The setting `matrix_service_user`.
- The tables `talk_ai_mx_rooms`, `talk_ai_mx_members`, `talk_ai_mx_messages` and
  `talk_ai_mx_outbox`: the migration `Version001100Date20261028` drops them with their
  indexes where they exist, and deletes the setting and the Matrix rooms' own keys
  (`context_`, `memory_`, `preview_off_` and `room_` of a token `mx-…`). Job and answer
  records of Matrix rooms stay until the retention removes them.

## 0.10.2 - 2026-10-25

### Fixed

- Asked to compare two files, the bot read one and said reading the other had failed. With
  a command line tool (AI-Hub's CLI mode) the model calls a tool by a block in its reply, and
  AI-Hub runs only the first block of a reply: the second read was dropped without a word,
  so nothing failed and nothing was logged. `read_file` now reads several files in one call
  (`ids`, up to eight, sharing the length one file may have), and the prompt says that only
  the first tool block runs and that a tool without a result did not fail.

## 0.10.1 - 2026-10-25

### Fixed

- Several files sent with one caption were answered as one: Talk posts each file as a message
  of its own, the caption on the last chosen, and its mobile apps post them side by side, so
  the captioned file could come first and the answer took only that one. The person's files
  without a caption right after a captioned file (within two minutes, until a message of
  someone else or a new caption) now belong to its question, and the answer waits for them
  until none came for four seconds (thirty at most).

## 0.10.0 - 2026-10-20

### Added

- **A new chat without deleting the conversation.** "new chat", "neuer Chat", "nowy czat",
  "start over" or `/new` (`/neu`, `/nowy`), or asked in other words (the tool `new_chat`):
  from then on the bot reads only the messages after it, and the conversation's summary and
  its earlier document jobs are no longer in its context. The messages stay in the chat. In
  a group only its moderators may, as the conversation is everyone's; in Talk and in Matrix
  alike. The start is the setting `context_<token>`.

### Fixed

- `share_file` with a Matrix room as the conversation shared with a Talk room that does not
  exist, so nothing arrived in Matrix: the file is now posted in the room, read with its
  owner's rights.

## 0.9.0 - 2026-10-20

### Added

- **The bot in Matrix.** An OCS API (`/ocs/v2.php/apps/talk_ai/api/v1/matrix/…`: messages,
  observe, redactions, reactions, joined, outbox, outbox/ack, posted, info) lets a Matrix
  adapter bring the bot into Matrix rooms with all its features: every tool, documents in the
  sandbox, files both ways, polls, the status message with its steps, cancelling with ❌ and
  rating with 👍/👎, answering edited questions anew and removing answers to removed ones. A
  person's message comes with their own login, so the bot answers with their rights, as in
  Talk.
- The setting `matrix_service_user`: the adapter's account, which reads the outbox; empty (the
  default) turns the API off.
- Tables `talk_ai_mx_rooms`, `talk_ai_mx_members`, `talk_ai_mx_messages` and
  `talk_ai_mx_outbox` (the Matrix rooms' history, kept under the retention).

### Changed

- Talk's polls and moderator check moved from `Reply` into `Conversation`, which now routes
  everything Talk-specific to Talk or Matrix.

## 0.8.0 - 2026-10-18

### Added

- **Images drawn with code** in the document sandbox. `create_document` takes the formats
  png, svg, webp and jpg: diagrams and flowcharts, schematic drawings, function graphs,
  posters, invitations, icons and flat illustrations, or changes to a shared image (crop,
  label, combine). The AI draws with SVG, Graphviz, matplotlib or Pillow, renders the image,
  looks at it at full size and at chat size, corrects it and posts it in the chat; the
  preview before delivery works as for documents. It does not make photos or the likeness of
  real people, and says so.
- The skill `image` (`skills/image/SKILL.md`): which tool for which image, sizes and
  formats, text on images, colour-blind-safe colours, SVG, Graphviz, matplotlib and Pillow
  practice; `textfit.py` measures, wraps and fits text with the real font and checks
  contrast.
- `render.sh` renders images (as PNG, a checkerboard where transparent, and a small copy);
  `check.py` checks them: it opens, its size, not blank, an SVG well-formed with a viewBox,
  nothing loaded from outside and only installed fonts.
- The sandbox image has Graphviz.
- The help names images in the workshop.

## 0.7.2 - 2026-10-18

### Fixed

- A file the bot posts (a document, an .ics file, a study set) can be forwarded to another
  conversation: the conversation's share of it now lets its members share it on (read and
  share; still nobody can change it there). Forwarding shares the file again into the other
  conversation as the one who forwards it, which a read-only share refused.

## 0.7.1 - 2026-10-17

### Fixed

- A new document with a new question gets the question answered for that document. The bot
  went on with the earlier task instead: a person shared a document with "make me a study
  sheet for this" while an earlier study sheet was the newest document job, and the bot
  made the earlier one again.
  - The files a message is about are now named with it: the files shared with it, or by
    its author since the bot last answered (a file first, the question after it). A caption
    no longer loses its file.
  - The prompt says that each message is a request of its own. The summary, the recent
    messages and the document jobs are background, continued only when the message asks for
    it ("again", "continue", "the same for…", a reply to it).
  - The document jobs in the context are marked as earlier work, not a to-do. The
    conversation's summary keeps what was left open as history, not as tasks to resume.

## 0.7.0 - 2026-10-17

### Added

- **Exams by the official rules** (tool `exam`). None of a state's, school's or year's rules
  are built in. The syllabus, operators, dates, aids and grading tables come from the
  official documents the person shares or names, read like any other file or page, and the
  prompt asks for them instead of memory. The tool computes:
  - marks to points or grades by a table (the usual German 15-point table by default; the
    whole percent or the exact one);
  - an error index with its deduction steps or its own scale (as for translations);
  - grades from weighted parts (e.g. content 70 / language 30);
  - written and oral exams combined;
  - the Abitur's Block I and II and average by the KMK formulas, and what a target grade
    needs;
  - a check that a practice exam's marks add up and that its requirement levels are
    balanced;
  - a study plan up to the exam dates, as calendar tasks.

  The tests reproduce real regulations (Hessen's OAVO, Anlagen 9a to 10b) with these
  generic rules.
- The skill `exam` for the document sandbox: a practice or mock exam with cover, material
  with line numbers, tasks with operators and marks, the marking scheme by requirement level,
  and the key from marks to grades (`grading_key.py`, any table).
- **Formulas as images** (tool `formula`, with the sandbox): LaTeX the chat's Unicode cannot
  show (nested fractions, matrices, integrals with limits, aligned derivations) is typeset
  by ziamath in a short-lived sandbox container and sent as an image. The sandbox image
  has ziamath and rsvg-convert. `skills/common/scripts/formula.py` gives documents the same
  formulas (PNG, SVG or MathML), and the skills ask for formulas to be typeset.
- A preference `studies` (school or university, subjects with levels, calculator, links to
  the official documents) that every answer uses.
- **Studies** (from a sample of 19 study programmes' module handbooks):
  - `grades`: averages by the rule of the Prüfungsordnung (ECTS or own weights, one or two
    decimals cut or rounded, best-of groups, double weights), module grades from their
    parts, the average the remaining credits need, foreign grades by the bayerische Formel,
    law exam points (0–18), and the workload and phases back from a deadline.
  - `measurement`: uncertainties for lab reports (GUM, DIN 1319): repeated readings (with
    t), Gaussian and maximum propagation with partial derivatives and an uncertainty budget,
    results rounded as the norms ask, and a weighted straight-line fit with χ²/ndf.
  - `numerics`: roots (Newton, bisection, regula falsi), integrals (trapezoid, Simpson),
    initial value problems and systems (Euler, Heun, Runge-Kutta 4), eigenvalues, and
    derivatives at a point, each with its table.
  - `law`: deadlines by §§ 187–193 BGB, with weekends and each federal state's holidays;
    the holidays of a year; and the text of a federal norm from gesetze-im-internet.de.
- `statistics` also does:
  - the binomial test as at school (rejection region, errors of the first and second
    kind, decision);
  - confidence intervals of a mean;
  - one-way ANOVA and Kruskal-Wallis;
  - Mann-Whitney U, Wilcoxon signed-rank and Spearman;
  - Cohen's d and Hedges' g.

  Each test also gives a line in APA style.
- `chemistry` also does:
  - pH of strong and weak acids and bases, exact and by the school's approximation;
  - buffers;
  - titration curves from the charge balance, with their characteristic points;
  - the law of mass action: the concentrations at equilibrium from Kc, or Kc from them.
- `informatics` also runs:
  - the accumulator register machine of German school glossaries, with a trace;
  - finite automata on words (deterministic or not, ε too);
  - regular expressions on words.
- The help names exams and studies.

## 0.6.0 - 2026-10-16

### Added

- The steps of a slow answer show in its status message while the bot works: with each
  tool it uses, the model says in one sentence what it does and why ("I read the timetable
  to find the exam dates"), and the line appears at the ticker's next look (three
  seconds), above the current step; the latest six stay. The answer then takes the
  message's place, so nothing of it stays in the chat. AI-Hub hands the app only a tool
  call's arguments, so the model writes the sentence into an argument of its own, `why`,
  which every tool takes and none of them sees. On by default; Administration → General,
  "Show the steps while answering" (`show_steps`), turns it off.

## 0.5.9 - 2026-10-15

### Fixed

- Voice messages are answered for real: without a caption, Talk names the shared file's
  Activity "file_shared" (0.5.8 waited for "{file}", so it still ignored them).
- The transcript the bot shows of a voice message is just what was said: the marking that
  tells the model it is data from outside no longer shows in the chat.

## 0.5.8 - 2026-10-15

### Fixed

- Voice messages are answered: Talk tells bots of them as a shared file without a caption
  (an Activity named "{file}"), which the bot took for no question. A voice message is
  transcribed (Nextcloud's speech-to-text, e.g. the External App stt_whisper2) and
  answered: always in a conversation with the bot alone, in a group when it replies to
  the bot.

## 0.5.7 - 2026-10-15

### Fixed

- A photo or file shared with a caption ("explain this picture") is answered: Talk tells
  bots of it as a system message, which the bot took for no question, so it waited for
  the next message. The caption is the question (in a group, it names the bot), and the
  file goes with it.
- An answer comes once: a long one (over 2000 characters) came cut short in the chat and
  again whole as a Markdown file, which read as two answers. Now the whole answer is one
  message; only one longer than Talk takes (30000 characters) still comes as a file.

## 0.5.6 - 2026-10-15

### Changed

- Only the result of a document job stays: its steps are no longer saved as a protocol in
  the person's files (`Talk-AI/<date>/Traces/`), no page images are kept, and the chat no
  longer names a protocol. The previews before a delivery are the only files saved on the
  way; their messages and files are removed when the job ends (for good, not into the
  trash bin). The protocols earlier versions saved are removed by the next clean-up run,
  whatever their age; the setting `trace_days` is gone.
- "delete my data" offers everything or the delivered documents (no protocols to delete).

## 0.5.5 - 2026-10-15

### Changed

- Watched, not timed: a command in the document sandbox runs as long as it makes progress
  (output or CPU time) and is stopped only when it has had neither for two minutes, or
  after an hour in all. The runner answers every ten seconds while it runs: the job keeps
  its heartbeat, its status message shows the command's last line, and "stop" ends the
  command at once. A document job has no time limit any more by default
  (`document_max_seconds` 0); it ends when it stops making progress or has used its
  tool calls. A job's container goes when nobody asked anything of it for half an hour.
- Every allowed tool goes with every question, always in the same order, and the room,
  its messages and settings go with the question instead of the system prompt: the
  system prompt is then the same for all questions, and the provider's prompt cache (an
  hour) serves it at a tenth of the price. The tool list chosen per question (0.5.4) was
  shorter but new each time, so it was never read from the cache; `more_tools` is gone.
- An AI turn that stalled (AI-Hub's command line stopped by its watcher) is asked again,
  like one that timed out.

### Fixed

- A document job no longer stops when the model writes a tool call in its own format
  (`<invoke name="bash">…`) after many rounds: the call is run, as a call written as plain
  JSON already was.
- A document job for a person whose storage is full ends at once with that reason,
  instead of failing at the delivery after all the work (66 tool calls in a test).
- The admin guide names the settings page as Nextcloud shows it: Administration →
  Assistant → AI in Talk.

## 0.5.4 - 2026-10-15

### Added

- A status message for every slow answer and document job: from ten seconds on it shows
  the current step and the time it runs, changed every twenty seconds, also while the AI
  works on a long turn without tools; the answer takes its place.

### Changed

- Half the prompt for most questions: a core of tools goes with every question, the
  others when the question points to them, all reachable through `more_tools`.
- The system prompt and the tools' list are the same for every conversation and person,
  so the provider's prompt cache can serve them; what differs is in the context.

## 0.5.3 - 2026-10-15

### Fixed

- The release publishes the sandbox images with the repository secret `PACKAGES_TOKEN`.

## 0.5.2 - 2026-10-15

### Added

- The document sandbox as an External App (`talk_ai_sandbox`, sandbox/exapp/): for
  servers where Nextcloud cannot run a runner with Docker; AppAPI deploys it, AI in Talk
  finds it. Jobs run as an unprivileged user under a seccomp filter without network.
- The release publishes the sandbox's and the External App's images.

### Fixed

- A model that does not answer in time (AI-Hub's command line connection) is asked
  again instead of ending the document job.

## 0.5.1 - 2026-10-15

### Added

- The document sandbox without a container runtime: the runner's Bubblewrap backend
  (`RUNNER_BACKEND=bwrap`, with an unpacked image as root or the host's packages).
- An optional package mirror for the sandbox (`RUNNER_NETWORK`, `RUNNER_PIP_INDEX_URL`,
  `RUNNER_NPM_REGISTRY`).
- An edited question is answered again, a deleted one takes its answer along.

### Fixed

- Tests and CI with Nextcloud 35 and later (`IUserFolder`, PHP 8.3).

## 0.5.0 - 2026-10-15

### Added

- Documents built with code in a sandbox (`create_document`): the model writes code
  (python-docx, openpyxl, python-pptx; docx, exceljs, pptxgenjs), renders the pages,
  looks at them, corrects, and delivers DOCX, ODT, XLSX, ODS, PPTX, ODP or PDF. A
  container per job (no network, read-only, limited), skills per format, structure
  and spelling checks, a diff when changing a document, a preview before delivery, a
  protocol per job.
- A queue of document jobs with status, restart after a server restart, cancelling by
  "stop" or ❌, "again" with changes, quotas per person and day.
- Conversation memory: a rolling summary, the documents of the conversation, the tools
  of earlier answers; long files read by the passages that fit the question.
- Confirmation for changes outside the chat, undo within 24 hours, sharing on request,
  deleting one's own data.
- Help, shortcuts, polls, voice messages, long answers as a file, a status message for
  slow answers, room settings and personal preferences.
- Administration: settings with explanations, health check, jobs, answers with request
  ids, statistics, house styles, emergency stop, debug mode; `occ talk_ai:check`,
  `talk_ai:jobs`, `talk_ai:stop`, `talk_ai:start`, `talk_ai:golden`.
- German and Polish translations.

### Changed

- Content from files, web pages, OCR and transcripts is marked with its origin as data.
- Each message is answered once, also when Talk delivers it twice.

## 0.3.0 - 2026-10-15

### Added

- **More subjects, computed rather than guessed:** curve sketching (zeros, extrema,
  inflection points, integrals), linear algebra and analytic geometry exact with fractions,
  t- and χ² tests, geography (places, distances, climate diagrams), music (scales, chords,
  intervals, transposition), finance (interest, loans with repayment schedules, break-even),
  and image studies for painters (value studies, composition grids, mirrored and blurred
  views).
- **Designed documents:** themes, cover pages, a table of contents, footnotes, callout boxes,
  columns, aligned and striped tables, highlighted code, and charts and images embedded in
  documents. Slides get an agenda, section slides, slide numbers and pictures; chat answers
  can carry charts and images.
- Calendar: repeating events, several events at once, and `.ics` files with the time zone.

### Fixed

- Tools are called reliably: tilde fences inside tool arguments work, the prompt says that
  the tools exist, and numbers given as text are accepted.

## 0.2.0 - 2026-10-15

### Added

- **Office files:** Word, Excel and PowerPoint (through OpenDocument and Collabora), flash
  cards, LaTeX formulas as formula objects, corrections, charts, timelines and mind maps.
- Reading speaker notes, sheet names, old Office files, and images and scans (OCR).
- **Exact tools:** a calculator with constants and distributions, statistics, units,
  chemistry, genetics, sport, and informatics (truth tables, encodings, SQL).
- Colour palettes and harmonies, calendar events and tasks, Wikipedia, OpenAlex, and
  citations by DOI, ISBN or URL.
- The bot is named after the AI that answers, and renamed when that changes.

### Fixed

- The hand-off to the app's process route went to the start page.

## 0.1.0 - 2026-10-14

### Added

- **A bot for Nextcloud Talk that answers through AI-Hub**, with the asking person's rights:
  in a conversation with one person it answers every message, with more people when it is
  named (`@AI`) or replied to.
- It reads the images, text, Markdown, CSV, Word, ODT, Excel, PowerPoint and PDF files shared
  in the conversation, finds the person's files by name, and searches the web when the AI
  connection can.
- It sends files into the chat: Markdown, text, CSV, HTML, JSON, ODT, or PDF (with
  Collabora), saved in the person's folder for the conversation.
