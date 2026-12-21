# AI in Talk: developer's guide

## Layout

- `app/talk_ai/`: the Nextcloud app (PHP, no build step).
  - `lib/Ai/`: the AI layer, see below. Nothing in it uses Talk or the rest of `lib/`.
  - `lib/Listener/BotInvokeListener.php`: Talk's in-process bot events (messages and
    reactions); decides whether to answer, takes "stop", preview answers, confirmations.
  - `lib/Service/Dispatcher.php`: hands work off the request (signed loopback to
    `/process` and `/document`; background jobs as fallback).
  - `lib/Service/Reply.php`: an answer: context (history window, summary, documents of
    the conversation, tool results), capabilities, tools, the status message.
  - `lib/Service/DocumentJob.php`: a document job in the sandbox: the agent loop.
  - `lib/Service/Jobs.php`, `Requests.php`, `Actions.php`: the job queue, the answer
    records (idempotency, tokens, tools), the undo records.
  - `lib/Service/Capabilities.php`, `Policy.php`, `Switches.php`, `Confirmations.php`,
    `Texts.php`, `Health.php`, `Settings.php`, `Golden.php`.
  - `lib/Service/Harvester.php`: the External App Harvester through AppAPI's `exAppRequest` as
    the asking person (recipe files, templates, jobs, log, shots, tests), resolved only when
    used; `tests/HarvesterTest.php` plays AppAPI.
  - `lib/Service/ContentSearch.php`: Findling's provider of Nextcloud's search (resolved by its
    class name, so Findling is no dependency) with a search query of its own, for
    `search_files`; `tests/ContentSearchTest.php` plays the provider.
  - `lib/Document/`: the built-in writers and readers, maths and subject tools.
- `sandbox/`: the image (`Dockerfile`) and the runner (`runner.py`: backends docker,
  bwrap and process; the socket protocol, or HTTP for AppAPI); `sandbox/exapp/` the
  External App (Dockerfile, start, HaRP tunnel, the seccomp wrapper `jobexec.py`,
  `appinfo/info.xml`).
- `skills/`: the guides and scripts for the model, mounted read-only at `/skills`.
- `tests/`: PHPUnit (no Nextcloud, no network: `FakeEngine` plays a scripted model behind
  the real `Hub` and `Loop`, a fake sandbox answers like the real one, Talk's events come
  as fixtures),
  `tests/golden/` (the document cases with the image), `tests/compat/` (Talk's API),
  `tests/server/check.sh` (the app on a real Nextcloud: what the administrator and other apps get),
  `tests/voice/` (the voice External App in its image: Piper per language, a task against a fake
  Nextcloud).
- `composer.json`: development tools only (PHPUnit, php-cs-fixer, Psalm); the app needs none.
  The tools need PHP 8.4 (`config.platform.php`, for PHPUnit 13); the app runs on PHP 8.2.

## Exams and studies without built-in rules

The exam and study tools (`lib/Document/Exams.php`, `Study.php`, `Measurement.php`,
`Numerics.php`, `Law.php`, `Equilibria.php`, `Machines.php`) compute; the rules of a state,
school, university or year (grading tables, steps of an error index, weights, syllabus,
operators, dates) are their arguments, which the model takes from the official documents the
person shares or names. Only rules valid everywhere are defaults: the usual German 15-point
table, the KMK formulas of the Abitur, §§ 187–193 BGB. `tests/ExamsTest.php` checks that
the generic rules reproduce real regulations (Hessen's OAVO, Anlagen 9a–10b), so the app
needs no update when an Erlass changes.

`formula` (in `Reply.php`) typesets LaTeX in a sandbox container with
`skills/common/scripts/formula.py` (ziamath to SVG, rsvg-convert to PNG); documents use the
same script.

Images are document jobs too: `create_document` takes png, svg, webp and jpg
(`DocumentJob::IMAGES`), and the job reads `skills/image/SKILL.md` (Graphviz, SVG,
matplotlib, Pillow; `textfit.py` for text that fits).

## The document job's tools

All paths stay inside `/work` (the runner refuses others). The job is one run of `Loop`
with its whole budget; a model that stops without `finish` is reminded, three times at most.
Page images come back with the result of `render_document` or `read_file`.

| Tool              | Arguments                                           | Result                                                                                       |
| ----------------- | --------------------------------------------------- | -------------------------------------------------------------------------------------------- |
| `bash`            | `command`, `timeout_s` (in all; 1800, at most 3600) | exit code, stdout, stderr (30 kB); stopped as stalled after 120 s without output and CPU use |
| `read_file`       | `path`, `offset`, `limit`                           | text with line numbers; images as image input; PDF text                                      |
| `write_file`      | `path`, `content`                                   | written                                                                                      |
| `edit_file`       | `path`, `old_string`, `new_string`, `replace_all`   | changed / not unique                                                                         |
| `list_files`      | `path`, `glob`                                      | paths and sizes                                                                              |
| `render_document` | `path`, `pages`                                     | pages as PNG (150 dpi) and the checks                                                        |
| `deliver_file`    | `path`, `target_folder`, `display_name`             | the file in Files and the chat (after a preview)                                             |
| `finish`          | `summary`, `open_issues`                            | ends the job (only after a delivery)                                                         |

Limits: tool calls (60), correction rounds (3), the same call at most three times; no
time limit by default, each step is watched for progress. The steps are not saved: the
server log's line per job names the versions of the prompt and tools
(`DocumentJob::VERSION`), and previews are removed when the job ends.

## The AI layer

`lib/Ai/` talks to the providers; the app asks it through `Hub`. It depends on Nextcloud's
public API only, so it can become an app of its own; `Engines::APP` names the app whose
settings it reads.

- `Engine` (interface): one model call, `turn(Request): Turn`; it never runs tools.
  `status(): Status` says what the engine can do now (images and how many, PDFs, search,
  structured answers, streaming, caching) and why not when it is not ready.
  `models()` lists the provider's models.
- `Request`: the system prompt, the tools (name → description and JSON schema), the
  messages, and the switches (search, answer schema, thinking, streaming callback, cache).
  A message is `{role: user|assistant|tool, parts}`; a part is text, image, document,
  tool call or tool result (see the class's comment).
- `Turn`: the words, the tool calls, the structured answer, the usage (tokens in, out,
  from the cache, cost), and an error word from `Errors`.
- `Loop`: runs a question: a turn, the tools (with the asking person's rights), their
  results back, until no tool is called, the caller's budget is used (then one more turn
  to answer), or one call (tool and arguments alike) runs a fourth time. It runs tool
  calls written as text, reports a failing tool to the model, cuts a result at 100 000
  characters, keeps only the latest images (the engine's limit), asks a busy provider the
  same turn again, and calls a heartbeat before each turn that may cancel.
- `Hub`: scenarios (system prompt, tools, search, answer schema, who may ask, budget),
  `ask()` with the result in the app's shape (`state`, `text`, `answer`, `tools`,
  `usage`, `error`), the context with the question (not in the system prompt, for the
  prompt cache), and the checks of images.
- `TextProtocol`: tools and answers in words, for engines without them
  (`{"tool_calls": […]}` and `{"tool_results": […]}`).
- `Engines`: the engine the administrator chose (app setting `ai_engine`), built with its
  settings from `Config`: one JSON value per engine (`ai_engine_<name>`), its key apart,
  encrypted with `ICrypto` and stored sensitive and lazy (`ai_secret_<name>_key`).
- `Http`: Nextcloud's HTTP client for the engines: timeouts, JSON, server-sent events, and
  errors as words (`429` rate-limited, `529`/`503` busy, `401`/`403` no-key), never with
  the key.
- `Engine/Anthropic.php`: the Messages API: native tools, images (20), PDFs as document
  blocks, prompt caching (the system prompt and tools for an hour, the conversation's end
  for a long run), web search on Anthropic's side, structured answers
  (`output_config.format`), adaptive thinking, streaming, usage from the response, the
  model list. Thinking blocks go back unchanged in the message's `raw`.
- `Engine/OpenAiCompatible.php`: chat/completions for OpenAI, OpenRouter, DeepSeek,
  Mistral, Groq, Ollama, vLLM and LM Studio: a base URL, an optional key, extra headers.
  Tools, images, structured answers and streaming can be switched off where a server
  claims them but fails; tools and answers then go by `TextProtocol`.
- `Engine/Gemini.php`: generateContent: function declarations, images and PDFs inline,
  Google Search, structured answers, thinking, streaming. Gemini 3's thought signatures go
  back with their calls; on Gemini 2.x, search and a structured answer are left out next to
  tools (the API takes them together only from Gemini 3).
- `Engine/ClaudeCli.php`: Claude Code on the server, for a subscription: `claude -p`
  with stream-json in and out, no saved sessions, no built-in tools (WebSearch and WebFetch
  for search), `HOME` set to the credentials' directory and nothing else of the server's
  environment, in a process group of its own that a timeout kills. Every flag is checked
  against `claude --help` of the installed version first. The question's tools are an MCP
  server, `Bridge/mcp.php`, which hands each call back over a private Unix socket (`0600`,
  a token with each call) to the PHP process running the question: `turn()` returns the
  calls the model made while the CLI waits for them, `Loop` runs them, and the next
  `turn()` writes the results to the socket. The CLI process lives in `Turn::$session`
  meanwhile, and goes on with the next question of a document job. Calls are paired by the
  tool_use id Claude Code sends in `_meta`. With MCP off, each turn is a process of its own
  and tools go by `TextProtocol`.
- `Engine/AntigravityCli.php`: Antigravity CLI (`agy`) on the server, for a subscription:
  `agy -p` with stream-json in and out, `HOME` set to the sign-in's directory, its updater
  off. Its own actions are denied by permission rules given with `--settings` for the run
  (never saved); the bridge is in the process directory's workspace configuration
  (`.agents/mcp_config.json`), every tool eager. A call is announced as a tool step named
  `mcp_talkai_<tool>` and carries no id to the bridge: `ClaudeSession::accept()` pairs it with
  the first announced call. Text only; the system prompt goes ahead of the first message. The
  CLI sums tokens per process: a turn's are the difference. The saved conversation is deleted
  when the session ends.
- `Engine/ClaudeSession.php`: a CLI process between turns (both CLIs): the bridge's socket and
  the calls waiting there.
- `Engine/VibeCli.php`: Mistral Vibe (`vibe`) on the server, for a Mistral subscription: headless
  (`--prompt-file`, `--system-prompt-file`, `--output streaming`, `--output-dir`) with `HOME` set
  to the sign-in directory (`.vibe/oidc_tokens.json`, `.vibe/oidc_tokens.sealed.json`, or
  `.vibe/.env`), updater and telemetry off. Every built-in tool is denied in a temporary
  `.vibe/config.toml` trusted for the run alone (`--trust`), together with `--approval-policy ask`,
  `--disabled-tools '*'` and `--max-turns 1`. One process per turn, so tools and structured answers
  go by `TextProtocol`. Token usage and cost come from `export.json`, text only, and the session
  journal under `HOME/.vibe/logs/session/` is removed once the process ends.
- `Engine/CodexCli.php`: OpenAI Codex (`codex`) on the server, for a ChatGPT subscription:
  headless `codex exec --json --ephemeral --skip-git-repo-check --sandbox read-only -` with `HOME`
  set to the sign-in directory (`.codex/auth.json`), updates and analytics off, and `shell_tool`,
  `multi_agent`, `plugins` and `apps` disabled (`--disable`). One process per turn (prompt on
  stdin), so tools and structured answers go by `TextProtocol`. Token usage comes from
  `turn.completed` (including reasoning tokens); `--ephemeral` persists no session files.
- `Service/Bots.php` (outside the layer): the further bots. The current bot is set where a
  request enters (Talk's event by its address, the hand-offs and jobs by the id they carry);
  `Engines::steer()` gives the layer that bot's engine, model and fallback for the request.
- `Engine/CliProcess.php`: the command line tools' processes: an argv array, never a shell.
- `Engine/TaskProcessing.php`: whatever provider Nextcloud has for chat with tools (else
  chat, else plain text with `TextProtocol`), through `IManager`; never our own provider.
- `Provider/`: the Hub as Nextcloud's TaskProcessing provider for text, chat, chat with tools
  (one turn: the caller runs its tools), summary and headline, so the Assistant, Mail and
  Talk's own features use the app's engine. Off unless `ai_provider` is on; a task without
  a person asks as `nextcloud`.
- `Tickets`, `TicketJob`, `Conversations`, `CleanJob`: questions that do not wait, and
  remembered conversations (see the OCS API below).
- `Engine/Fallback.php`: the chosen engine and the fallback chain (`ai_fallback`); a turn goes
  to the next when one is not ready, busy, rate-limited or failing.
- `Limits`, `Counters`: questions per person and minute and at once (`talk_ai_ai_slots`), and
  the use per day and engine (`talk_ai_ai_daily`).
- `Admin`: what the settings page and `occ talk_ai:engine` do with the engines.

## OCS API

The AI layer for other clients, at `/ocs/v2.php/apps/talk_ai/api/v1/`, with the person's
login (a session or an app password) and the header `OCS-APIRequest: true`. Only scenarios
registered with `'ocs' => true` can be asked; the app registers `assistant` (no tools, web
search where the engine has it). Questions run with the asking person's rights and limits.

| Method and path   | Parameters                                                                                                                 | Answer                                                                                                                                                                             |
| ----------------- | -------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET status`      |                                                                                                                            | `ready`, `reason`, `provider`, `model`, `images`, `maxImages`, `search`, `documents`, `scenarios` (name → description)                                                             |
| `POST ask`        | `scenario`, `messages` (`[{role, text}]`, the question last), `conversation`, `images` (`[{type, data}]`), `search`, `bot` | `202` with `id`; `400` with `error` (see below); `404` `no-bot`, `403` `not-allowed` for `bot`; `429` when too many questions                                                      |
| `GET result/{id}` |                                                                                                                            | `state` (`queued`, `running`, `done`, `error`), `text`, `answer`, `usage`, `tools`, `error`; `404` for an unknown or another person's ticket                                       |
| `POST forget`     | `conversation`, `save`, `summary`                                                                                          | drops a remembered conversation; with `save` first as Markdown in *AI conversations* in the person's files (`saved`: its path), with `summary` with the model's summary at the top |

A question gets a ticket at once and is worked out apart (a signed request to the app's own
`/api/v1/run`, else a background job); results are kept 30 minutes. With `conversation` (a
token of the client's), only the last message counts: the remembered turns are the history,
kept 40 turns and 12 hours from the last use (`ai_conversation_turns`,
`ai_conversation_hours`), words only. With `bot` (a further bot's id, one the person may use;
empty: the main bot) the question is worked out with that bot's engine, model and fallback,
as the External App does for the bot that took a call.

```bash
curl -u ewa:APP-PASSWORD -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  -X POST https://cloud.example/ocs/v2.php/apps/talk_ai/api/v1/ask \
  -d scenario=assistant -d conversation=tab-1 -d 'messages[0][role]=user' -d 'messages[0][text]=Hello'
```

Errors: `not-ready`, `no-key`, `no-cli`, `no-model`, `user-not-allowed`, `app-not-allowed`,
`no-scenario`, `empty`, `busy`, `rate-limited`, `timeout`, `no-images`, `too-many-images`,
`image-too-large`, `image-type`, `bad-answer`, `provider:<message>`.

## Skills

`skills/<format>/SKILL.md` with `scripts/`. The model gets the list (from
`skills/README.md`) and reads a skill before building. `common/scripts/`:
`render.sh` (PDF, page images, contact sheet; an image as one page and a small copy),
`check.py` (package, opening, pages, fonts, structure, formulas, spelling; for images size,
blankness, and an SVG's outside references and fonts), `diff.py` (what a change changed and kept),
`lo_update.py` (fields, contents, recalculation, conversion with LibreOffice's UNO).

When changing a skill, the prompt or a tool's description: raise the version, run
`tests/golden/run.sh` (CI does) and `occ talk_ai:golden` with the model in use.

## Tests

```bash
composer install && vendor/bin/phpunit
docker build -t talk-ai-sandbox:test sandbox/ && tests/golden/run.sh talk-ai-sandbox:test
docker build -t talk-ai-voice-exapp:test -f voice/exapp/Dockerfile . && docker run --rm \
  -v "$PWD/tests/voice:/tests:ro" --entrypoint python3 talk-ai-voice-exapp:test -m unittest discover -s /tests
python3 tests/compat/talk_api.py
```

### Calls

`voice/exapp/call.py` is the bot in a call; `tests/voice/test_call.py` its unit tests (in the
image, as above). `tests/voice/call_e2e.py` runs a whole call against Talk's high-performance
backend without a Nextcloud: the aio-talk image, a caller (an internal client too) that asks
"Was ist die Hauptstadt von Deutschland?" aloud, and the bot with Whisper, Piper and an `ask()`
that answers a fixed five-sentence one; it passes when the bot heard the question, said every
part of the answer (its own log: `said N/N parts`, no `stopped speaking`), and the caller heard
the greeting and the answer to its last sentence (written down by Whisper; the last word only
roughly, as Whisper misspells a rare word).

Every SDP the bot (and the test's caller) sends goes through `call.for_janus()`: aiortc gives
SHA-256, SHA-384 and SHA-512 DTLS fingerprints, and Janus refuses an SDP with any but SHA-256 or
SHA-1 from 1.4.6 on (aio-talk of 2026-12-17 on); the signaling server then answers the offer
with `processing_failed`.

`tests/voice/language_rows.tsv` is the table of utterances that may or may not change the call's
language (call, said, Whisper's language, the call's language after, why, review), one row each,
from the reviews' probes; `test_the_language_rows` fails on any row whose result changes, and on
a lost row (it pins the rows' count and hash). `tests/voice/tools/language_rows.py` builds it:
it reads each probe's `(call, said, Whisper's language, wanted)` rows (with `ast`, never running
the probe), answers them with the new `call.py` and with older ones (`--old 1.4.2=…`), labels
them, and refuses to write the table when an older version was right and the new one is not. A
review adds its probe to the command; the tool prints the new count and hash for the test. The
labels: empty (as wanted), "either" (the probe accepts both results; the current one is pinned,
and a change that flips it is a decision to state in the PR, not a regression), "miss: wants X"
(a request no version follows), "known false switch (as …)" (a switch every older version made
too), "by design" (the name alone, heard in that language) and "accepted …" (a trade-off the
reviews accepted). A row changes only when such a known case is fixed; new cases go in as new
rows (by hand, they are kept when the table is rebuilt).

```bash
docker network create callnet
docker run -d --name talk --hostname talk --network callnet -e NC_DOMAIN=nc.test -e TALK_HOST=talk \
  -e TURN_DOMAIN=talk -e TALK_PORT=3478 -e TURN_SECRET=turnsecret -e SIGNALING_SECRET=sigsecret \
  -e INTERNAL_SECRET=internalsecret --user 1000 ghcr.io/nextcloud-releases/aio-talk:latest
docker run --rm --network callnet -v "$PWD/tests/voice:/tests:ro" --entrypoint python3 \
  talk-ai-voice-exapp:test /tests/call_e2e.py
docker rm -f talk && docker network rm callnet
```

On a real Nextcloud with PostgreSQL in Docker, as CI's job `server` does (the shared action
`nextcloud-app-server` of `dawid/ci-actions`): the app store's release upgraded to the checkout,
its background jobs, disabling and enabling, `tests/server/check.sh` and no error of the app in
`nextcloud.log`. `--keep` leaves the containers running at `http://localhost:8080` (`admin`, the
password in the script) to look at them.

```bash
curl -fsSLO https://git.ciepiela.org/dawid/ci-actions/raw/branch/main/nextcloud-app-server.py
python3 nextcloud-app-server.py run --app-dir app/talk_ai --nextcloud 32 --apps spreed \
  --check tests/server/check.sh
```
