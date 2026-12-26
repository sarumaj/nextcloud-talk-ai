# AI in Talk: administrator's guide

## Requirements and compatibility

| Part                          | Supported                                                              | Without it                                      |
| ----------------------------- | ---------------------------------------------------------------------- | ----------------------------------------------- |
| Nextcloud                     | 32 to 36                                                               | –                                               |
| Talk (spreed)                 | the version of each Nextcloud above (checked in CI against its API)    | –                                               |
| An AI connection              | an engine chosen under Administration → Assistant → AI in Talk (below) | the bot cannot answer                           |
| A model with tool calls       | any engine's model that calls tools                                    | chat, reading files and summaries only          |
| Image input                   | optional                                                               | photos via OCR; document layout checked as text |
| Nextcloud Office (Collabora)  | optional                                                               | files as OpenDocument only, charts as SVG       |
| pdftotext, pdftoppm (Poppler) | optional                                                               | no PDFs; scanned PDFs without OCR               |
| Tesseract (+ languages)       | optional                                                               | no text from photos and scans                   |
| A speech-to-text provider     | optional                                                               | voice messages are not understood               |
| A text-to-speech provider     | optional, e.g. the External App talk_ai_voice (below)                  | voice messages are answered in text only        |
| The document sandbox          | optional                                                               | no documents built with code                    |
| Harvester (an External App)   | optional, with AppAPI; switched on by `harvester`                      | no Harvester recipes or job diagnosis           |
| Findling                      | optional; used where it is enabled for the person                      | files are found by their names only             |
| PHP zip                       | required                                                               | –                                               |

`occ talk_ai:check` (with `--deep`, also inside a sandbox container) and the
administration page show each part: present, version, and what is lost without it.

## Installing

1. Install the app (app store, or the release archive into `custom_apps/` and
   `occ app:enable talk_ai`). It installs the bot in Talk.
2. Choose and set up the AI connection (below); `occ talk_ai:check` should show tool calling.
3. Moderators enable the bot per conversation (conversation settings → Bots). It then
   posts a notice of who processes the messages (set the text or the provider's
   location under Administration → Assistant → AI in Talk).
4. Background jobs should run by cron, better every minute (systemd timer) or with a
   worker (`occ background-job:worker`): queued answers and document jobs wait for
   them when the direct hand-off fails.

## The AI connection

The app talks to the AI itself. Choose an engine under Administration → Assistant → AI in
Talk (AI connection), or with `occ talk_ai:engine`:

| Engine            | For                                                                  | Needs                                                                                         |
| ----------------- | -------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| `anthropic`       | Claude by API key                                                    | a key from console.anthropic.com                                                              |
| `gemini`          | Gemini by API key                                                    | a key from aistudio.google.com                                                                |
| `openai`          | OpenAI, OpenRouter, DeepSeek, Mistral, Groq, Ollama, vLLM, LM Studio | a base URL; a key where the server needs one                                                  |
| `claude-cli`      | Claude with a subscription (Claude Code on the server)               | the `claude` binary, a directory with its login for the web server's user, PHP's command line |
| `antigravity-cli` | Gemini with a subscription (Antigravity CLI on the server)           | the `agy` binary, a directory with its sign-in for the web server's user, PHP's command line  |
| `vibe-cli`        | Mistral with a subscription (Mistral Vibe on the server)             | the `vibe` binary, a directory with its sign-in for the web server's user                     |
| `codex-cli`       | ChatGPT / OpenAI with a subscription (OpenAI Codex on the server)    | the `codex` binary, a directory with its sign-in for the web server's user                    |
| `taskprocessing`  | whatever AI Nextcloud has (another app's provider)                   | a TaskProcessing provider for chat                                                            |

Keys are encrypted in the database and never shown again; the page and `--show` say only
whether one is set. Features a server claims but fails at (tools, images, structured
answers, streaming) can be switched off per engine. A base URL may be plain `http://` and on the
server's own network (Ollama, vLLM): only administrators set it, and it is the point of those. A
fallback chain names the engines that answer, in order, when the chosen one is not ready, busy,
rate-limited or failing (5xx).

```bash
# An API key, from stdin (never as an argument: the process list and the history show those).
printf '%s' "$KEY" | occ talk_ai:engine anthropic --model claude-opus-5-5 --key-stdin
occ talk_ai:engine anthropic --use --fallback openai    # questions go to it, then to openai
occ talk_ai:engine openai --base-url http://localhost:11434/v1 --model qwen3 --off images
occ talk_ai:engine                                      # every engine, ready or why not
occ talk_ai:engine anthropic --show                     # its settings; the key as set or not set
occ talk_ai:models anthropic                            # the models its API offers
occ talk_ai:ask "What is 2 + 3?"                        # one question through the app
occ talk_ai:ask --scenario probe "Call ping"             # whether the model calls tools
```

Claude Code on the server: install it for the web server's user, log in once with `HOME`
set to a directory of its own (`sudo -u www-data HOME=/var/lib/talk-ai/claude claude`,
then `/login`), and give that directory as `--home`. The app runs it with that `HOME` and
nothing else of the server's environment, without its own tools, and gives it the bot's
tools through a small MCP server over a private socket; `occ talk_ai:check` names any flag
the installed version lacks.

Antigravity CLI (`agy`, Google's successor of Gemini CLI) on the server, for an Antigravity
subscription: install it for the web server's user, sign in once with `HOME` set to a
directory of its own (`sudo -u www-data HOME=/var/lib/talk-ai/antigravity agy`, then the
sign-in it offers), and give that directory as `--home`. Without a desktop keyring it keeps the
sign-in in a file there. The app runs it with that `HOME`, its updater off
(`AGY_CLI_DISABLE_AUTO_UPDATE`) and nothing else of the server's environment; every action of
its own that touches the server (commands, files, URLs) is denied for the run, and the bot's
tools come through the same MCP server as Claude Code's. It takes text alone: images and
documents of a question are not shown to it (the bot names them). `--effort` sets its
reasoning effort; `occ talk_ai:models antigravity-cli` lists the subscription's models. Each
run's conversation is deleted from its home when the process ends. Google's terms let it run as
a tool of another program, but the subscription is one person's: let only that person ask the
bot that uses it.

Gemini CLI (`gemini-cli`) is no longer an engine: Google stopped serving it to personal
subscriptions on 2026-06-18. Gemini answers through `antigravity-cli`, or through `gemini` with
an API key.

Mistral Vibe (`vibe`) on the server, for a Mistral subscription: install it for the web server's
user, sign in once with `HOME` set to a directory of its own
(`sudo -u www-data HOME=/var/lib/talk-ai/vibe vibe`, completing the OAuth device sign-in it
offers), and give that directory as `--home`. Without a desktop keyring it stores its OIDC tokens
in `.vibe/oidc_tokens.json` there (a `.vibe/.env` with `MISTRAL_API_KEY` is accepted too). The app
runs it headless (`--prompt-file`, `--output streaming`, `--output-dir`) with that `HOME`, its
updater and telemetry off, every built-in tool denied in the temporary working directory's
`.vibe/config.toml` (trusted for the run alone via `--trust`), `--approval-policy ask`,
`--disabled-tools '*'`, and `--max-turns 1`. Because headless Vibe runs one prompt per process,
tools and structured answers always go as text (`TextProtocol`). It takes text alone: images and
documents are left out (the bot names them). `--effort` maps to `--thinking` and
`--max-budget-usd` to `--max-price`; `occ talk_ai:models vibe-cli` reads Vibe's cached model
catalogue. Each run's session journal is deleted from its home when the process ends. As with the
other subscription CLIs, let only the subscriber ask a bot that uses it.

OpenAI Codex (`codex`) on the server, for a ChatGPT subscription: install `@openai/codex` for the
web server's user, sign in once with `HOME` set to a directory of its own
(`sudo -u www-data HOME=/var/lib/talk-ai/codex codex login --device-auth`, completing the OAuth
device flow it prints), and give that directory as `--home`. Without a desktop keyring it stores
its credentials in `.codex/auth.json` there. The app runs it headless (`codex exec --json
--ephemeral --skip-git-repo-check --sandbox read-only -`) with that `HOME`, updates and analytics
off, shell, multi-agent, plugins and apps disabled (`--disable`), and `approval_policy="never"`.
Because headless `codex exec` runs one prompt per process (fed on stdin, leaving no temporary
files outside a Landlock sandbox), tools and structured answers go as text (`TextProtocol`).
`--effort` maps to `-c model_reasoning_effort=…`, and `search` toggles Codex's web search
(`live` or `disabled`). It takes text alone (images and documents are named, not shown). As with
the other subscription CLIs, let only the subscriber ask a bot that uses it.

In a sandbox around the CLI (Landlock, a container) that lets it start no other program, its
tools cannot reach the app's MCP server (PHP): switch MCP off (`--off mcp`). Tools then go as
text, a process per step, with the earlier steps as separate blocks so the provider's prompt
cache serves them.

Limits (Administration, AI limits and access): questions per person and minute (10), questions
at once on the server (4; more wait a minute, then get "busy"), tool calls per answer (20;
document jobs have their own), images per question, the size of a tool's result, remembered
conversations (40 turns, 12 hours), and who may ask (everyone, or groups). The use per day
and engine (questions, errors, tokens, cost where the provider reports it) is on the page and
in `occ talk_ai:check`; no message content is kept for it. Per scenario (answers in Talk,
memory, document jobs, the OCS API, Nextcloud's features) another engine, model or an extra
instruction can be set.

Nextcloud's own AI features (Assistant, Mail, Talk's summaries) can use the app's engine:
switch on "Nextcloud's Assistant, Mail and Talk use this engine". Their tasks count against
the limits as the account `nextcloud` where they have no person.

### More than one bot

Besides the bot, further bots can answer with an engine of their own: *Claude* with a
subscription and *Gemini* as the cheaper one, side by side. Each is a bot of its own in Talk
(enabled per conversation like any bot), with its own name, engine, model and fallback, and
optionally the people and groups it answers alone: a subscription is one person's, so a bot
on someone's subscription answers that person. Everything else is shared: the tools, the
limits, the access settings and the memory of a conversation. Further bots and their engine
settings can be configured in **Administration settings → AI in Talk → Further bots**, or from
the command line with `occ talk_ai:bot` and `occ talk_ai:engine`:

```bash
occ talk_ai:bot gemini --name Gemini --engine antigravity-cli --user dawid
occ talk_ai:bot gemini --model gemini-4-carbon --fallback gemini   # change it
occ talk_ai:bot                                                    # every bot, ready or why not
occ talk_ai:bot gemini --remove                                    # from Talk and every conversation
```

In a conversation with several of them, people name the one they mean (`@Gemini …`), or reply
to its message; a question without a name, where no one else is in the conversation, gets one
answer, from whichever bot takes it first. In a call, the bot named at the start of an utterance
answers it ("Gemini, …", see "Calls"); the rest goes to the conversation's call bot, the
default: the bot when it is enabled there, else the first enabled further bot (by id), leaving
out one that does not answer the caller (its people and groups). A moderator chooses another with
`/call <name>` in the chat (`/call default` goes back; `/call` alone says which one it is),
kept in the app config as `call_bot_<SHA-1 of the token>`. After a mention ("@Gemini /call", in a
group) it is a command only when the mention names one of the app's bots there; that bot
answers it. An edited question is answered
again by the bot that answered it. Scenario overrides (engine, model) apply to the bot only: a
further bot keeps its engine and takes only a scenario's extra instruction.
`occ talk_ai:check` lists each bot.

### People's own sign-ins

A subscription is one person's. Instead of one shared sign-in, each person can sign in to a CLI
engine with their own account, self-service, under **Personal settings → AI in Talk**: their
questions in Talk (and in the app's other ways in, such as the OCS API and Nextcloud's
Assistant) and API keys bound to them then run on their own login, which nobody else's
questions use. Every CLI engine has one, each offered on its own; the personal settings list
each offered engine with its own sign-in, status and sign-out:

| Engine            | How the person signs in                                                                                     | Kept in the home                           |
| ----------------- | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------ |
| `antigravity-cli` | `agy`: login menu (the runner chooses Google OAuth), a URL on `accounts.google.com`, the code pasted back   | `.gemini/antigravity-cli/…-oauth-token`    |
| `claude-cli`      | `claude setup-token`: a URL on `claude.com`, the code pasted back; the token it prints (a year) is kept     | `.claude-oauth-token` (given as a token)   |
| `codex-cli`       | `codex login --device-auth`: a link on `auth.openai.com` and a one-time code to enter there; nothing pasted | `.codex/auth.json` (`.codex` made first)   |
| `vibe-cli`        | a Mistral API key pasted on the page (Vibe signs in only through its interactive wizard)                    | `.vibe/.env` (`MISTRAL_API_KEY`)           |

Claude Code gets a kept token as `CLAUDE_CODE_OAUTH_TOKEN` (from `.claude-oauth-token` in its
home, the shared home too); Claude's token is taken out of what the runner saves of the screen.

```bash
occ config:app:set talk_ai personal_login_antigravity-cli --value yes          # offer it
occ config:app:set talk_ai personal_fallback_antigravity-cli --value no        # Talk: sign in first
occ config:app:set talk_ai personal_fallback_api_antigravity-cli --value yes   # keys: shared login
occ config:app:set talk_ai personal_homes --value /var/lib/talk-ai/people     # where (optional)
occ talk_ai:personal-login                       # who is signed in, as whom, since, last used
occ talk_ai:personal-login remove anna --engine=antigravity-cli
occ talk_ai:personal-login remove anna           # all of anna's
```

| App config                       | Default | Meaning                                                            |
| -------------------------------- | ------- | ------------------------------------------------------------------ |
| `personal_login_<engine>`        | `no`    | people may sign in to the engine with their own account            |
| `personal_fallback_<engine>`     | `yes`   | Talk: someone without a sign-in of their own gets the shared login |
| `personal_fallback_api_<engine>` | `no`    | the same for an API key bound to a person                          |
| `personal_homes`                 | –       | the directory of the homes (absolute); default below               |

Without `personal_fallback_*`, a person without a sign-in of their own gets "sign in first"
(the bot says where; a fallback chain goes on to its next engine). An engine where personal
sign-ins are not offered answers everyone with its shared sign-in, as before. The policy is
about people with an account: guests, federated people and Nextcloud's own tasks (no person)
always get the shared sign-in, so with a personal subscription as the shared one, keep such
bots out of conversations with guests. Turning `personal_login_<engine>` off again stops new
sign-ins and their use; people can still sign out of what is left.

**Homes:** a directory per person and engine, `<root>/<hash of the user id>/<engine>`, used as
the CLI's `HOME` instead of the shared one. `<root>` is `personal_homes`, else
`<datadirectory>/appdata_<instanceid>/talk_ai/personal-homes` (in Nextcloud's data directory,
which the web server does not serve). Every directory is 0700 and the web server user's; a
symbolic link where one of them should be is refused. Next to each home are a record of the
account the CLI named, since when and when it was last used (never a credential), and while a
sign-in runs its working files (`login/`), outside the home. A sandbox around the CLI must give
each run that one home: see below. The person's homes go when their user is deleted, when they
sign out, or with `occ talk_ai:personal-login remove`; the hourly clean-up removes what an
abandoned sign-in left. A sign-out that could not remove everything says so (an error, not
"done"). A deleted user's API keys are revoked too, so that a new user with the same id gets
none of them.

**Signing in:** *Sign in with your … account* starts the CLI's own sign-in in the person's
home, apart from the web request (`lib/Ai/Bridge/login.php`, with PHP's command line, in a
terminal of its own), as in the table above: the page shows the URL (on the provider's host
only) and a device code where there is one, takes the code to paste back where the CLI asks for
one, and says "Signed in" once the sign-in file is in the home (as whom, where the CLI names
the account). Only that URL, a device code, the account and Claude's token are taken from what
the CLI prints. One sign-in per person at a
time, ten minutes at most; starts (10) and codes (30) per ten minutes and person are limited.
Only the person themselves starts, sees and ends their sign-in (the requests carry no user id);
administrators see who is signed in, not the credentials, and remove one with occ. A personal
sign-in's errors stay out of the engine's monitoring, which is about the shared sign-in.

**Sandbox (Landlock):** every home belongs to the web server user, so only a sandbox around the
CLI keeps one person's run from another's files. A wrapper that fixes the CLI's home (as
HomeLab's `ai-cli-sandbox`) must accept a `HOME` of the form `<root>/<32 hex digits>/<engine>`
(its real path, no link on the way, directly under the root) and give the run that directory
alone, read and write: no other person's home, not the shared one, not `<root>` itself or the
`login/` directory beside the home. Any other `HOME` than the shared one must be refused, never
quietly replaced by the shared home (the person would then use the shared subscription). The
engine's directory name goes with the tool (`agy` with `antigravity-cli`, `claude` with
`claude-cli`, `codex` with `codex-cli`, `vibe` with `vibe-cli`); a token the wrapper hands over
itself (Claude's) comes from the chosen home alone. The
sign-in, the questions, the model list and the clean-up all run through the same wrapper. The
shared home must not contain `<root>`. Without such a wrapper the CLI runs as the web server user,
which can read every home.

### Migrating from AI-Hub

Until 0.11 the app answered through the app AI-Hub; from 0.12 it connects itself and AI-Hub is
no longer used (it can be removed if no other app needs it). After the update the bot says it
is not set up until an engine is chosen. Copy from AI-Hub's settings:

| AI-Hub                                   | AI in Talk                                                |
| ---------------------------------------- | --------------------------------------------------------- |
| Provider Claude, API                     | engine `anthropic`                                        |
| Provider Gemini, API                     | engine `gemini`                                           |
| Provider OpenAI-compatible (its URL)     | engine `openai`, the same base URL                        |
| Claude, command line (its path and home) | engine `claude-cli`, the same binary and home             |
| Gemini, command line                     | engine `antigravity-cli`, or `gemini` with an API key     |
| The model, per provider or for the app   | the engine's model                                        |
| The additional prompt for the app        | scenario *Answers in Talk*, extra prompt                  |
| The allowed users                        | access by groups (a group of those people)                |

API keys have to be entered again (AI-Hub keeps them encrypted for itself): on the page, or
`printf '%s' "$KEY" | occ talk_ai:engine anthropic --key-stdin --use`. Conversations remembered
in AI-Hub are not taken over; the bot's memory of each conversation in Talk stays.

## The document sandbox

Documents built with code run in a container per job, started by a small runner
(`sandbox/runner.py`) on the same server:

- Build the image: `docker build -t talk-ai-sandbox:latest sandbox/` (or pull it from
  the project's registry), as the user that runs the runner, ideally with rootless
  Docker or Podman (`DOCKER=podman`).
- Copy `skills/` somewhere readable by all (it is mounted read-only into the
  containers; updating it needs no app release) and `sandbox/runner.py`.
- Write a random token to a file only the runner's user can read.
- Run the runner as a service with `RUNNER_SOCKET`, `RUNNER_TOKEN_FILE`, `RUNNER_IMAGE`,
  `RUNNER_SKILLS`, `RUNNER_MAX_JOBS` (jobs at once, default 3), `RUNNER_CPUS`,
  `RUNNER_MEMORY_MB`, `RUNNER_DISK_MB`, `RUNNER_MAX_SECONDS` (a job's container at most,
  default 4 hours), `RUNNER_JOB_IDLE_SECONDS` (a job nobody asks anything of is removed,
  default 30 minutes), `RUNNER_EXEC_IDLE` (a command without output and CPU use is stopped,
  default 120 s), `RUNNER_EXEC_MAX_SECONDS` (a command at most, default 3600).
- Make the socket's folder visible to Nextcloud (a bind mount into its containers) and
  set `occ config:app:set talk_ai sandbox_socket --value /run/talk-ai-sandbox/runner.sock`
  and `occ config:app:set talk_ai sandbox_token --value … --lazy --sensitive`.

Each container: no network, read-only image, user 10001 without capabilities and
without new privileges, writable only `/work` (in memory) and `/tmp`, the CPU, memory,
process and time limits; removed when the job ends or its time is up. It sees nothing of
Nextcloud: the app copies the chosen files in and the result out.

As an External App (no runner of your own): install **talk_ai_sandbox** with AppAPI
(Administration → External Apps, or `occ app_api:app:register talk_ai_sandbox <daemon>
--info-xml https://git.ciepiela.org/dawid/nextcloud-talk-ai/raw/branch/main/sandbox/exapp/appinfo/info.xml`).
AI in Talk uses it by itself when no runner socket is set (`sandbox_exapp` names
another ExApp, empty switches this off). An ExApp's container may neither start
containers nor use namespaces, so each job runs there as an unprivileged user without
capabilities under a seccomp filter that refuses network sockets, ptrace, mount and
namespaces, with limits for memory, processes, time and space, one job at a time:
weaker isolation than a container per job, which is why the runner of your own comes
first when both exist.

Without container runtime: `RUNNER_BACKEND=bwrap` runs each job with Bubblewrap
(unprivileged user namespaces must be allowed) in a folder below `RUNNER_JOBS_DIR`,
without network, with the skills read-only. Its root is `RUNNER_ROOTFS` (the sandbox
image unpacked once, e.g. `podman export $(podman create talk-ai-sandbox) | tar -xC
/var/lib/talk-ai-sandbox/rootfs`; then everything works) or the host's `/usr` and `/etc`
(the host then needs the image's packages). Memory, processes and CPU time are limited
by `prlimit`, the working space is checked after each command; CPUs are not limited and
the isolation is weaker than a container's (no cgroups). Without either, the bot writes
documents with its built-in writers.

Package mirror (optional): give the job containers a network that reaches only your
mirror (`RUNNER_NETWORK`, made by you, e.g. an internal Docker network with a proxy) and
`RUNNER_PIP_INDEX_URL` / `RUNNER_NPM_REGISTRY`; the model may then install missing
Python and Node packages from it. By default there is no network at all.

## Spoken replies

The bot answers a voice message in text and, with a text-to-speech provider installed, also
as a voice message (setting `voice_replies`, *Answer voice messages by voice too*, on by
default): the answer's prose (no code, links, formulas, tables or citation marks), up to
1200 characters ending on a sentence, then "the rest is in the chat", in the language the
answer is written in (German, Polish or English; else the person's). It goes through
Nextcloud's text-to-speech (TaskProcessing `core:text2speech`), with the input `language`
for a provider that takes one. Any failure leaves the text answer alone (logged at info).

The External App **talk_ai_voice** is such a provider: Piper on the server's CPU, with a
German (thorsten), Polish (gosia) and English (lessac) voice baked into its image, as MP3,
which every Talk client plays (the iOS app has no Ogg/Opus). Install it with AppAPI
(Administration → External Apps, or `occ app_api:app:register talk_ai_voice <daemon>
--info-xml https://git.ciepiela.org/dawid/nextcloud-talk-ai/raw/branch/main/voice/exapp/appinfo/info.xml`),
or build its image yourself from the repository's root (`docker build -f
voice/exapp/Dockerfile .`). About 1 GB of image, 100 MB of memory per voice used, and a few
seconds of one CPU per sentence. Nothing leaves the server. The Assistant's *Generate speech*
can use it as well.

## Calls

A person alone with the bot in a conversation (where it answers every message; no other
person, any number of bots) can call it (setting `voice_calls`, *Answer calls*, on by default).
One of the app's bots takes the call, the conversation's call bot (see "More than one bot"):
its name greets, its engine answers. When they start the call, AI in Talk
(`Service\Calls`) asks the External App talk_ai_voice to join; it takes part as a voice:

- **Several bots:** the other bots enabled in the conversation that answer the caller (their people
  and groups) and are ready go along; no other bot can be addressed. An utterance that begins with a
  bot's name is asked to that bot, everything else to the call bot. The name may follow "Hey", "Hi",
  "Hallo", "Hej", "Okay", "Cześć" and the like; case and accents do not count, nor spaces in it
  ("Chat GPT" for ChatGPT). A further bot also answers to its id and, when its name has several
  words, to the first (of three letters or more) when no other bot's name has it; a name is up to
  three words, apart by spaces or hyphens. Whisper mishears names, so a near one counts too when a
  comma, a period, "!", "?", ":", ";" or the end follows it: one letter off for names of four or
  five letters, two from six ("Jemini,", "Dżemini,", "Klaud,"); names of three letters or fewer only
  as they are. The closest name wins, then the longest ("Gemini Pro" over "Gemini"), then the call
  bot and the order above. The name is left out of the question when such a mark or the greeting
  sets it apart ("Gemini, wie spät ist es?" asks "wie spät ist es?"); otherwise ("Gemini ist ein
  Sternbild?") and when it is all that was said, the question is what was said. Utterances asked
  together (said while an answer was coming) go to the first bot named among them. Each bot
  remembers its own part of the call. The bots are those of the call's start: one enabled or
  disabled meanwhile counts from the next call. With one bot, nothing of this: it is asked what was
  said, as before. The answers come one after the other in the call's one voice, never two at a
  time; the log names the bot (`heard N characters (de) for Gemini`).
- **In the call** through Talk's high-performance backend (the signaling server with Janus), as
  an *internal client*, as Talk's recording server does: it needs the backend's internal secret
  (the signaling server's `[clients] internalsecret`; in Nextcloud AIO's and the aio-talk
  image's `INTERNAL_SECRET`), set in AI in Talk:
  `occ config:app:set talk_ai call_internal_secret --sensitive --value=<secret>`. It is no
  participant of the conversation: every client plays its audio, but Talk shows no tile for it.
  The addresses (the signaling server, STUN and TURN with fresh credentials) come from Talk's
  settings for the caller. The External App's container must reach the signaling server
  (HTTPS) and the TURN server (UDP or TCP 3478 by default).
- **Hearing:** it cuts the person's speech into utterances (voice activity, webrtcvad) and
  writes each down with Whisper on the CPU (faster-whisper, the `small` model in the image),
  in German, Polish or English.
- **Hearing short answers:** while the bot is quiet (and has been for 0.6 s), a quarter of a
  second of voice is an utterance: a "Ja", "Nein", "Tak" or "Yes". A short "mhm" or "okay"
  then is no question, unless the bot asked one, nor a short noise Whisper writes as "you" or
  "Thank you.". Over the bot, half a second is needed (a short sound there pauses it: `went
  on: a short sound …`), except for a short answer over the last half second of the bot's
  own question ("Soll ich mehr erzählen?" "Ja."). A sound too short while the bot is quiet
  is logged once in 10 s, with the count since (`N short sound(s) from <session>: no
  question`; the rest when the person leaves).
- **Speaking over it:** a sound while the bot talks pauses it at once and it holds the rest;
  so does speech already going on when the bot begins to talk (it waits for the person, and
  says "one moment" only when nobody speaks). A sound that ends as noise, or that is not
  `CALL_BARGE_IN_MS` (400 ms, at most 1200) of speech nearly in a row within 1.5 s, lets it go
  on (`went on: a short sound …`, `went on: no speech …`; `went on: no audio …` when their
  audio stops coming, a stalled connection), so a cough, a click, a television or a fan costs
  at most a moment. An utterance ends after 0.8 s of silence; when it ends while the bot
  holds, the soft tone says it was heard, Whisper writes it down (one pass, in the call's
  language), and the bot goes on a second later at the latest: a longer "mhm" costs about 1.8
  s of silence after it. When the transcript is a question, the rest of the answer it
  interrupted is dropped (`stopped speaking: speech from <session> after X s, Y s unsaid,
  parts said 1/4`) and the question is written down again (its language found) and answered;
  a question over a newer answer (the person's second question), or speech that began before
  the bot talked, leaves the answer alone, which is said and the question answered after it.
  Speech that begins while the person's previous sound still holds the bot, or within 0.6 s of
  it ("Mhm … and what about Bonn?"), goes on from that sound: a question then stops the answer
  that sound was made over (none, when the bot was waiting for them). The same goes for a
  question right after another person's sound over the answer (one says "mhm", the other
  asks).
  No question: a listener's "mhm", "mm-hmm", "okay", "ja, ja", "ach so", "alles klar", "tak",
  "no tak", "I see" (up to four such words, a word Whisper repeats counted once; a "yes" to
  the bot's own question is an answer; asked with "?", as in "Alles klar?" or "Ja?", they are
  questions), the bot's own words heard back, what Whisper writes for a breath ("Thank you.",
  "you", "Danke.": after an answer it is the person's own and is answered) or its other
  inventions: subtitle credits when they are all that was heard (also followed by "Vielen
  Dank.", "Tschüss", "Bye", "Ciao", "Bis bald" or "See you next time"), a credit word with a
  broadcaster ("Mit Untertitel im Auftrag des ZDF, 2020", "Copyright WDR 2021"), a
  broadcaster with a year ("SWR 2020"), the community credits ("Untertitelung aufgrund der
  Amara.org-Community", "Napisy stworzone przez …"), a bare
  "Untertitel" or "Copyright", a farewell to viewers; never a question with "?" ("Untertitel
  von Netflix, wie schalte ich die ein?") nor a broadcaster alone ("ARD und ZDF", "BBC": an
  answer to the bot) (`went on: no question …`; after the bot, `no question: N characters,
  <why>`). When Whisper fails on what was said over the bot, it is written down again for the
  answer, and only then judged as above (`could not write down what <session> said over the
  bot: …`). Speech that is not for the bot (someone in the room
  talking to the person) holds it as long as they speak, and is then asked as a question; when
  the bot waited for a person (it began while they spoke), it keeps waiting through their next
  sentences and a cut after 30 s of speech, and says the answer when they are done.
  `CALL_BARGE_IN_MS=0`: it is never paused nor stopped by speech.
- **Its own echo:** the person's microphone also hears the bot from their speakers. While the
  bot plays, incoming audio is speech only above the level its own voice comes back at, learnt
  per person from 2 s of a part playing while they are quiet and nobody holds the bot (12 dB
  over the median or 6 dB over the loudest tenth, whichever is higher, between 6 and 40 dB
  below what the bot sends; not from their speech nor its first frames). Until it is learnt,
  the line is `CALL_ECHO_DB` (15) dB below what the bot sends; in the first 0.3 s of each part
  (a sentence, or sentences of at least 80 characters together), while the browser's echo
  cancellation adapts anew, it is 10 dB higher, and at least 5 dB below what the bot sends.
  `CALL_ECHO_DB=0` turns the guard off. What Whisper writes down that is (nearly) all one
  stretch of a part the bot played in the last 30 seconds is its own words, no question; with
  "?" only when it is the end of a question the bot asked ("know more about its history?"),
  never its greeting. So the person's "Since 1990?" is a question, but a repeat of the bot's
  own choice ("Berlin oder Bonn?" after "Meinst du Berlin oder Bonn?") is taken for its echo.
  Each `went on` and `stopped speaking` names the level heard and the line; each answer's
  `said …` line the frames taken for its echo and, once learnt, each person's echo (median
  and loudest tenth, in dB under the bot). Headphones avoid the echo altogether.
- **A second device:** a person in the call on two devices (a phone beside the laptop) is
  heard twice: the same words from both within a second are asked once (`no question: … the
  same as from another session`). There is no echo cancellation between the devices, so the
  bot's voice from one reaches the other's microphone and the guard may not keep it out.
- **Answering:** each utterance is asked through the OCS API as the person, in the scenario
  `call` (short answers meant to be heard, web search where the engine has it), as one
  remembered conversation: the same engine, limits and groups (`ai_groups`) as the person's
  other questions. The call's language changes with a question of four words or more in
  another, unless it begins with a request for one ("Antworte bitte auf Englisch", "Please
  answer in German", "Sprich Englisch, sie versteht kein Deutsch", "Go back to German,
  please": that language; "back", "go", "change", "twitch", "zurück", "zmień" or "przełącz"
  only with "to", "zu" or "na" right after, so "Back then I learned it in German" keeps it). A
  shorter
  one changes it when it asks for a language: a preposition right before its name ("Auf
  Deutsch", "In English", "Po polsku"), a request verb at the start, also with "bitte", "mal" or
  "doch" before the name ("Sprich Englisch", "Sprich bitte Englisch", "Speak German"; not "I
  speak German"), "to" after "switch", "back", "change" or "go" ("Switch to German", "Go back to
  German"; not "Talk to German people", nor with a noun after the name: "Change to German food";
  after "go", "back" or "twitch" only polite words or thanks may follow: not "Go to German, then
  lunch"), "zu" after "wechsle", "wechsel" or "zurück" ("Wechsel zu Englisch"), Polish "na" at the
  start or after "przejdź", "zmień" or "przełącz (się)" ("Na angielski", "Przełącz się na
  angielski"; not "Idę na angielski", "Przełącz na niemiecki kanał", nor German "Na Englisch"),
  "bitte" before the name alone or with "sprechen" ("Bitte Englisch", "Bitte Englisch
  sprechen"; not "Bitte Englisch lernen"), the name alone with "please", "bitte" or "proszę"
  ("English, please"), a contrast ("Deutsch, nicht Englisch!"), a correction ("Nein,
  Englisch!", "No, in English!", "Nie. Po polsku."); or when it names one language and Whisper
  heard it in that language (a short sentence in it, "Deutsch ist schwer", switches too: the
  person speaks it). Not a question ("Kannst du Englisch?"), not a question's verb ("Sprichst
  du Englisch"), not a name with a negation right before it ("Nicht auf Englisch!", "No German,
  please.", also with hesitation dots: "Nicht... auf Englisch!") or right after it ("Deutsch
  nicht", "English, no thanks"); "nein", "no" or "nie" set apart by a comma, a period or "!"
  before the name is a correction. A negation that belongs to another name or another clause
  does not block it ("English, not German.", "Mów po angielsku, ona nie rozumie"), nor one with
  a degree word set apart after a request ("Sprich Englisch, nicht so schnell"); a request taken
  back or put off at its end is none ("Sprich Englisch, nein, lieber nicht", "Switch to German,
  but not now"). "Okay, stop", "No." or "Thank you." keep the language, however
  sure Whisper is of their English.
  Piper speaks the answer (the call's voice), sentence by sentence (not split at "z. B." or
  "e.g."): the first is made alone and heard while the rest is made, the others three at a
  time as soon as the one before is queued. What has no word to say (a Markdown rule "---",
  "…", "—") and emoji are left out; a part Piper cannot voice is skipped (`could not say part
  2/3: …`); an answer with nothing to say (only emoji or "---") is said to have failed (`no
  answer: nothing in it to say`), as is a question that fails in any other way (`could not
  answer: …`, or `could not write down …` when Whisper failed on all of it; a question that
  stopped the bot keeps its first transcript), and the next one is answered. Emoji are left
  out, signs such as "C♯", "♥" or "♀" are kept. After each answer the
  log says `said 4/4 parts, gaps 0.0 s, late up to 20 ms, 0 frames taken for its echo`: gaps
  are silence while sentences were still being made (a busy CPU), the lateness how late the
  audio track was woken at most (late by more than 0.2 s, it skips ahead instead of sending a
  burst the browser would drop).
- **While it works:** a short soft tone (two rising notes) as soon as the person stops
  speaking, before Whisper writes it down: the question is taken. Without an answer three
  seconds after they stopped (`CALL_THINKING_SECONDS` of the External App) it says "one
  moment", then plays a quieter single tick every 2.5 seconds (`CALL_PULSE_SECONDS`, at least
  0.5) until the answer's first words play, so that a long answer never sounds like a dropped
  call. `CALL_CUES=0` turns the tones off (the "one moment" stays). The log names, per
  question, the seconds it took to write it down, to answer it and to say its first word (no
  text).
- **Ending:** it leaves when the call ends, when nobody else is in it for 20 seconds, or after
  `CALL_MAX_MINUTES` (30) of the External App, saying so: nothing is said after its goodbye,
  and it leaves 5 s after the goodbye's length even when the line plays nothing any more. A
  setting that is no (finite) number is taken at its default; `CALL_MAX_MINUTES` is at least
  1, `CALL_ALONE_SECONDS` at least 5. A question heard during the goodbye is not asked.
  `CALL_MAX_ACTIVE` (2) calls at once; more ring unanswered. `WHISPER_THREADS` (2) CPU threads
  for Whisper.
- **Not joining:** without the secret, without talk_ai_voice installed and enabled, in a
  conversation with more people, for a guest, where none of the app's bots is enabled or none
  answers the person, where the bot is switched off, or when the AI may not answer the person:
  the call rings as before. Where one of the app's bots is enabled, the log says why at info
  level (`AI bot: not joining the call in <token>: …`).
- **Resources:** the image grows to about 2 GB (Whisper's model, aiortc); a call takes about
  700 MB of memory (Whisper loaded at the first call and kept), one or two CPUs while it
  transcribes and speaks, and audio of about 50 kbit/s each way.
- **Privacy:** nothing of the call is stored by the External App; the questions and answers go
  where the person's other questions go (the engine; the remembered conversation for its time).

## Settings (Administration → Assistant → AI in Talk)

**Where its settings are:** *Administration settings → Assistant → AI in Talk* (Nextcloud names
the section *Assistant*, in German *Assistent*, in Polish *Asystent*). Every setting has an
explanation on the page, and each change is saved as it is made: the line at the bottom of the
window says *Saved.*, or why not (a value out of range is also marked at its field). The AI
connection and the scenarios have buttons of their own (*Use this engine and chain*, *Save the
scenarios*). The same keys work with `occ config:app:set talk_ai <key> --value …`.

- **General**: the bot on or off (emergency stop), guests and federated participants, the steps
  shown while answering (`show_steps`), spoken replies to voice messages (`voice_replies`, see
  above), calls (`voice_calls`, see above), messages per answer (history window), the model's
  context size, the notice when the bot is enabled, Harvester's recipes and jobs (`harvester`, off
  by default; see below).
- **Features per group**: writing files, the document sandbox, the web, the calendar,
  Harvester, and youth mode (no web search; content for minors), each for named groups or
  everyone.
- **Quotas**: document jobs, seconds and (estimated) tokens per person and day; costs
  per million tokens for the statistics.
- **Document sandbox**: tool calls, time and correction rounds per job, the container's
  limits, the folder for documents, the wait for an answer to a preview. When the folder is
  moved from the default `Talk-AI`, a target folder in `Talk-AI` that the model still names
  (from paths in older chats) goes into the configured folder instead, unless it is in a folder
  the person made there (its first folder after `Talk-AI/` exists, as `Talk-AI/Archiv`, so
  `Talk-AI/Archiv/Rechnungen` stays too): then that one is used. A date-shaped folder
  (YYYY-MM-DD, as `Talk-AI/2026-12-16`) and `Talk-AI` itself always move, even if they exist,
  and so does everything when the folder for documents is itself inside `Talk-AI`.
- **Retention**: records and memories (90 days), delivered documents (never, by default).
  Document jobs keep nothing of their steps: no protocol, no page images; previews are
  removed (for good, not into the trash bin) when the job ends.
- **Emergency stop**: conversations and people switched off; also
  `occ talk_ai:stop all|room <token>|user <id>` and `occ talk_ai:start`. Stopped for all, the
  OpenAI-compatible API answers 503 as well.
- **House styles**: templates, logo, colours and fonts per group, uploaded on the page
  (kept in the app's data, not in anyone's files).
- **Debugging**: questions and answers in the log for some hours, masked; off by
  default.

The page also shows the health check, the document jobs (cancel a running one), the
answers with their request id (in the log too) and the tools they ran, statistics
(jobs, success, run time, tokens and cost per person, conversation and day), and the
golden set per AI connection.

## Harvester

With the External App [Harvester](https://git.ciepiela.org/dawid/nextcloud-harvester)
(appid `harvester`) installed and enabled through AppAPI, and `harvester` switched on (General;
`occ config:app:set talk_ai harvester --value yes`), the bot gets two tools, for the people of
the feature's groups (Features per group; empty: everyone) and never for guests:

- `harvester_recipe`: checks a recipe file with Harvester (`POST /api/recipes/import`; a refused
  one goes back to the model with Harvester's problems, to fix and try again), saves an accepted
  one as the person's template (`POST /api/templates`; Harvester keeps 50 a person, the oldest
  go first) and posts its `.harvester.json` into the chat and the person's folder, with a link to
  Harvester's page; lists and shows the person's templates (`GET /api/templates`), and deletes
  one after their yes. The model is given a compact description of the recipe format (from
  Harvester's guide) and may read the target page with `read_url` for its selectors.
- `harvester_job`: the person's jobs and how they stand (`GET /api/jobs`), a job's latest log
  lines (`GET /api/log`, 40 by default, 200 at most, 400 characters a line), the picture of
  its browser at the last failed step (`GET /api/jobs/<id>/shot`, as an image where the engine
  takes images), its recipe file (`POST /api/recipes/export`), a test of a website job's recipe
  (`POST /api/jobs/<id>/test`: Harvester walks it and downloads nothing; the tool waits up to
  90 s for log lines, later ones are read with the log), a try of the listing of a job of any
  other source (`POST /api/try`, Harvester's *Try the address*: what a run would fetch, skip or
  already has, nothing downloaded; up to 75 s): a saved job as it is, a recipe file checked as an
  import first and tried as a new job, or a recipe with a job tried as the fix it would make; the
  model gets the outcome or the error with its hint, the counts, ten files with their paths, tags
  and states, the source's notes and a mailbox's folders. No account field is sent: Harvester
  uses the saved job's own. A fixed recipe goes into the job (`PUT /api/jobs/<id>`) after the
  person's yes.

Every request goes through AppAPI's `exAppRequest` as the asking person, so Harvester answers
with that person's templates and jobs only. The tools never make or run a job, never call
Harvester's credentials route, and hand the model no account or session: a job's options and
the address of a page that asked for a person stay out of the job list, and a value a recipe
fills into a field that looks like a password's is shown as `(hidden: kept from the job)` and
taken from the job again when a fix is applied. A fix changes the recipe and the options in the
file; the job's name, folder, schedule, time zone, tags and account stay. A saved template and
an applied fix can be undone for 24 hours ("undo"; a fix that changes the sign-in's steps has
made Harvester forget the job's kept session, which undo does not bring back). Reading,
testing and trying need no yes; in a conversation with others, showing the person's Harvester
asks first, as their calendar does. The health check shows whether Harvester is installed and
switched on.

## Evaluating a model

`occ talk_ai:golden <test account> [T-01 …]` runs the acceptance cases as real document
jobs with the AI connection the app uses now, judges the files with the sandbox's checks,
and keeps the result per provider and model (shown on the page). Run it after changing
the model and before letting everyone use it.

## Privacy

- Messages that address the bot, the files it reads for an answer and the documents
  it builds go to the AI provider of the chosen engine (and its fallbacks), nowhere else.
  With a local server (Ollama, vLLM) nothing leaves the server.
- All tools act with the rights of the person asking. Private things (their calendar,
  their own files) are shown in a group conversation only after their yes.
- Changes outside the chat (calendar entries, shares, deleting, a Harvester job's recipe)
  need the person's yes, for exactly one action, and can be undone for 24 hours.
- Nothing of questions or answers is logged unless debugging is switched on.
- A spoken reply is made by the text-to-speech provider the administrator installed; with
  talk_ai_voice on the server itself, nothing of it leaves the server.
- People can delete their data themselves ("delete my data": all records, preferences
  and memories; or the delivered documents).
- API keys are encrypted in the database and shown nowhere; the sandbox never sees them. A
  command line engine gets only its own login directory as `HOME`, none of the server's
  environment, and no tools of its own.
- The `law` tool reads federal norms from gesetze-im-internet.de, as `read_url` reads other
  pages (only the norm's address goes there). The exam and grade tools compute in PHP; the
  rules of a state or university come from the documents people share or name.
- `formula` typesets LaTeX in a short-lived sandbox container (ziamath, no network), like a
  small document job: with one job at a time it waits for a running document, and says so.

## Monitoring

Whether the bot can answer depends on its engine's sign-in or key, which can run out, be revoked
or hit a subscription's limit long before anyone notices in the chat. The app keeps, per engine,
when it last answered and when and why a turn last failed, from the questions people ask anyway:
the same for every engine and subscription, without a request of its own. A sign-in that ran out
shows as `no-key` after the last answer, whatever the provider's message.

`occ talk_ai:metrics` prints this for the engines in use (the chosen one, the fallback chain and
the scenarios' own) in Prometheus' text format, e.g. for node_exporter's textfile collector;
`--probe` first asks each ready engine the connection test's short question (a small request
each), so that an engine nobody used lately still shows whether it is signed in; `--probe-stale`
asks only those that failed since their last answer or have not answered for a day, which suits
an hourly timer. Prometheus can
also scrape `/index.php/apps/talk_ai/metrics` with a bearer token: set one with
`occ config:app:set talk_ai metrics_token --sensitive --lazy --value "$(openssl rand -hex 32)"`.
Without it the route answers 404, and a wrong token is throttled as a wrong password is.

| Metric                                               | Meaning                                                                          |
| ---------------------------------------------------- | -------------------------------------------------------------------------------- |
| `talk_ai_engine_info`                                | an engine in use: `role` (chosen, fallback, scenario), `provider`, `model`       |
| `talk_ai_engine_ready`                               | set up (no model call)                                                           |
| `talk_ai_engine_auth_ok`                             | 0: not signed in, or the last turn failed for the sign-in or key                 |
| `talk_ai_engine_last_success_timestamp_seconds`      | the last answer (0: never)                                                       |
| `talk_ai_engine_last_error_timestamp_seconds`        | the last failed turn (0: never)                                                  |
| `talk_ai_engine_failing_info`                        | failing since its last answer, with the error word (`error`: no-key, busy …)     |
| `talk_ai_engine_credential_expiry_timestamp_seconds` | the end of the day in the engine's setting "Sign-in or key valid until"          |
| `talk_ai_metrics_timestamp_seconds`                  | when the metrics were made (a textfile that stopped being written shows its age) |

No provider says when a sign-in runs out, so the date is the administrator's: a token of
`claude setup-token` holds a year from the day it was made. Enter it on the page or with
`occ talk_ai:engine claude-cli --expires 2027-11-05`. The metrics hold no key, prompt or answer.

## OpenAI-compatible API

Other self-hosted apps (openGym's AI Coach, anything that speaks OpenAI's chat completions) can
use the engines of AI in Talk through an OpenAI-compatible API, without knowing which provider
answers or how (an API key, an OpenAI-compatible server or a CLI on a subscription). It is off
by default; switched off, its routes answer 404. While the bot's emergency stop for everyone is
on (`occ talk_ai:stop all`), every request with a valid key answers 503 (`service_unavailable`,
`Retry-After: 300`) until `occ talk_ai:start`; a request already running finishes.

The switch and the keys are under **Administration settings → AI in Talk → OpenAI-compatible
API**: the keys with their models, limits, user, creation and last use; models and limits change
as they are edited (saved at once); *Create key* shows the new key once, with a button to copy
it; *Revoke* ends a key at once. The same from the command line:

```bash
occ config:app:set talk_ai openai_api --value yes
occ talk_ai:api-key create opengym --models=engine/anthropic \
  --rate-per-minute=10 --daily=500 --concurrent=2
occ talk_ai:api-key            # the keys, their models, limits, last use; the models there are
occ talk_ai:api-key revoke opengym
```

The key (`tai_…`) is printed once: AI in Talk keeps only an HMAC of it (with the instance's
secret) and compares in constant time. A wrong key answers 401 and counts against the caller's
address as a wrong password does.

**Base URL:** `https://<your Nextcloud>/index.php/apps/talk_ai/v1` (with pretty URLs also without
`/index.php`). The key goes as `Authorization: Bearer <key>`; no Nextcloud login, no CSRF token.

| Model id        | Answers with                                                              |
| --------------- | ------------------------------------------------------------------------- |
| `talk-ai`       | the bot: the chosen engine and its fallback chain                         |
| `bot/<id>`      | a further bot (`occ talk_ai:bot`): its engine, model and fallback         |
| `engine/<name>` | one engine alone (`engine/anthropic`, `engine/claude-cli` …), no fallback |

`--models` names the ids a key may use (`*`: all); `GET /v1/models` lists only those. The limits
per key: requests per minute (`--rate-per-minute`, 10), per 24 hours (`--daily`, 500) and at
once (`--concurrent`, 2: a CLI engine takes a minute or more per answer); 0 switches one off. Over
a limit the answer is 429 with `Retry-After`. Each request also takes one of the questions at
once on the server (`ai_concurrent`, shared with Talk), waiting up to 20 seconds, else 503. The
per-person rate (`ai_rate_per_minute`) and the access groups apply to people in Talk, not to keys.

```bash
curl -s https://cloud.example.com/index.php/apps/talk_ai/v1/chat/completions \
  -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' \
  -d '{"model": "engine/anthropic", "response_format": {"type": "json_object"},
       "messages": [{"role": "user", "content": "Three warm-up exercises, as JSON?"}]}'
```

What a request may hold:

- **Messages:** `system` and `developer` (together the system prompt; the bot's own prompt and
  tools are not used), `user` and `assistant`; content as a string or text parts. Images as
  `image_url` parts with `data:` URLs only (PNG, JPEG, GIF, WebP, 5 MB each), where the engine
  takes images; else 400. The server fetches no URL a client names.
- **`response_format`:** `json_object` or `json_schema`: natively where the engine has structured
  output (Anthropic, Gemini, OpenAI-compatible with *structured*, Claude Code's `--json-schema`),
  else asked for in the prompt. Either way the answer is checked against the schema (type, enum,
  required, properties, items, const, anyOf/oneOf, additionalProperties false, number, string and
  list bounds, `$ref` within the schema; not `pattern` or `format`), and the model is asked once
  more with what did not fit; a second miss is 502 `invalid_model_output`.
- **`max_tokens` / `max_completion_tokens`** go to the engines over HTTP; **`temperature`** to
  Gemini and OpenAI-compatible servers other than api.openai.com (whose reasoning models refuse
  it); the CLI engines take neither. Other parameters are ignored.
- **`stream: true`:** server-sent events in OpenAI's chunk format, ending with `data: [DONE]`
  (`stream_options.include_usage` adds the usage chunk). Text comes as the engine writes it,
  except for a JSON answer, which comes whole once checked. An error after the first chunk comes
  as an event `{"error": …}`; an engine that fails after it streamed text is not followed by its
  fallback (the answers would run together).
- **Not supported:** `tools`, `functions` and `tool` messages (400), `n` other than 1.
- **Usage:** the provider's token counts where it reports them, else zeros.

Errors are OpenAI's `{"error": {"message", "type", "code", "param"}}`: 400 a bad request, 401 a
wrong key, 403 a model the key may not use, 404 an unknown model, 429 a key's limit or the
provider's rate limit, 502 a failed engine or an answer that did not fit the schema, 503 an
engine not ready, the server busy or the emergency stop, 504 an engine that took too long. What
a provider or CLI said stays out of the answer and the log line (key name, model and error word;
never messages or keys); the engine's last error is on the administration page and in the metrics.

**Timeouts:** an answer runs in the request, as long as the engine takes (each engine's own
timeout, 600 seconds by default per turn; a repaired JSON answer takes two; a fallback chain
one per engine); PHP's `max_execution_time` is lifted for it. The web server and any proxy
in front must let a request run that long: PHP-FPM's `request_terminate_timeout`, nginx's
`fastcgi_read_timeout` / `proxy_read_timeout`, Apache's `Timeout`. A streamed request sends a
keep-alive comment every 15 seconds while the engine thinks, which keeps a proxy's read
timeout from ending it; a request without streaming is silent until the answer, so prefer
streaming for CLI engines. A client that goes away ends a streamed request and its CLI process.

**Monitoring:** `talk_ai_api_requests_total`, `talk_ai_api_failures_total` and
`talk_ai_api_duration_seconds_total` per key and model in the metrics (Monitoring, above), and
the questions in the use per day and engine.

**Subscriptions:** a CLI engine on a personal subscription (Claude, ChatGPT, Gemini plans)
answering other apps through this API may conflict with the provider's terms; metered API-key
engines do not. Give each key only the models it should use.

**For a person:** `--user=<uid>` binds a key to a Nextcloud user; it is recorded and the
requests run for that person. Where they signed in to an engine with their own account
([People's own sign-ins](#peoples-own-sign-ins)), the key's requests to that engine use it;
without one, a bound key gets 503 `personal_sign_in_required` unless
`personal_fallback_api_<engine>` lets the shared sign-in answer.

### openGym

In openGym: *Admin dashboard → AI Coach*, provider *OpenAI-compatible endpoint*, base URL
`https://<your Nextcloud>/index.php/apps/talk_ai/v1`, the key from `occ talk_ai:api-key create
opengym --models=…`, and as the model one of the key's ids (e.g. `engine/anthropic`). openGym asks
for JSON answers and checks them itself.

## Logs and troubleshooting

Log lines start with "AI bot:" and carry the request id (`request`), which the
administration page shows for each answer. `occ talk_ai:jobs` lists the document jobs
with their outcome, tool calls and rounds; the server log has a line per job. The steps
themselves are not kept.
