# SPDX-License-Identifier: AGPL-3.0-or-later
"""AI in Talk: calls. The bot answers a call in a conversation where it answers every
message (a person alone with it): AI in Talk (lib/Listener/CallListener.php) asks this
External App to join, and it takes part as a voice.

How it is in the call: through Talk's high-performance backend (the signaling server and
Janus) as an internal client (its internal secret, like Talk's recording server and SIP
bridge): no participant of the conversation, so Talk shows no tile for it, but every
client plays its audio. It publishes one audio stream and subscribes to the audio of the
people in the call.

What it does with their audio: the speech is cut into utterances (webrtcvad: voice
activity), each written down by Whisper on the CPU (faster-whisper, the model in the
image), asked as the person through AI in Talk's OCS API (the scenario "call": short
spoken answers; the call is one remembered conversation), and the answer spoken by Piper
(voice.py) into the call. A sound while it talks pauses it; speech that goes on for
CALL_BARGE_IN_MS stops it (barge-in), and a short sound (a cough, "mhm") lets it go on. Its
own voice coming back through the person's microphone is not taken for theirs (Hearing).
Nothing of the call is kept here; the question and answers go where every question to the
bot goes.

It leaves when nobody is in the call any more, when the call ends, when AI in Talk says
so (POST /call/leave) or after CALL_MAX_MINUTES.

The protocol: nextcloud-spreed-signaling's docs/standalone-signaling-api-v1.md; the
message handling follows nextcloud/live_transcription (AGPL-3.0-or-later), which only
listens.
"""

import asyncio
import base64
import collections
import fractions
import hashlib
import hmac
import json
import os
import re
import secrets
import threading
import time
import urllib.parse

# Talk's call flags.
IN_CALL = 1
WITH_AUDIO = 2

SAMPLE_RATE = 48000
FRAME_SAMPLES = 960  # 20 ms at 48 kHz: what WebRTC's Opus sends
VAD_RATE = 16000
VAD_FRAME_MS = 30
VAD_FRAME_BYTES = VAD_RATE * VAD_FRAME_MS // 1000 * 2

MAX_MINUTES = float(os.environ.get("CALL_MAX_MINUTES", "30"))
MAX_ACTIVE = int(os.environ.get("CALL_MAX_ACTIVE", "2"))
# Seconds the bot waits in a call nobody (else) is in, at the start and after the last left.
ALONE_SECONDS = float(os.environ.get("CALL_ALONE_SECONDS", "20"))
# Seconds after the person stopped speaking before the bot says it is thinking.
THINKING_SECONDS = float(os.environ.get("CALL_THINKING_SECONDS", "3"))
# Seconds between the soft ticks while the answer is still coming, after "one moment".
PULSE_SECONDS = float(os.environ.get("CALL_PULSE_SECONDS", "2.5"))
# Whether the bot plays its tones: one when it has heard a question, ticks while it waits.
CUES = os.environ.get("CALL_CUES", "1").lower() not in ("0", "false", "no", "off")
ANSWER_TIMEOUT = float(os.environ.get("CALL_ANSWER_TIMEOUT", "180"))
# Milliseconds of speech over the bot before it stops its answer (barge-in); a shorter sound
# only pauses it. 0: the bot never stops for speech.
BARGE_IN_MS = int(os.environ.get("CALL_BARGE_IN_MS", "400"))
# The echo guard: while the bot plays, what comes in this many dB below what it sends is its
# own voice coming back, not the person (0: no guard). In the first SETTLE_SECONDS of each part
# (the browser's echo cancellation still adapting) the margin is SETTLE_DB.
ECHO_DB = float(os.environ.get("CALL_ECHO_DB", "15"))
SETTLE_DB = 5.0
SETTLE_SECONDS = 0.3
# How long after the bot's sound its echo can still come back (network, speaker, microphone).
ECHO_SECONDS = 0.6
# The bot's own words heard back within this many seconds are no question.
ECHO_WORDS_SECONDS = 30
# The audio track waking later than this skips ahead instead of sending a burst of frames.
LATE_SECONDS = 0.2
# Parts of an answer made ahead of the one playing.
AHEAD = 1

LANGUAGES = ("de", "pl", "en")
SAYINGS = {
    "hello": {"de": "Hallo{name}, hier ist {bot}. Was kann ich für dich tun?",
              "pl": "Cześć{name}, tu {bot}. W czym mogę pomóc?",
              "en": "Hello{name}, this is {bot}. What can I do for you?"},
    "thinking": {"de": "Moment.", "pl": "Chwileczkę.", "en": "One moment."},
    "failed": {"de": "Das hat leider nicht geklappt. Versuch es bitte noch einmal.",
               "pl": "Niestety się nie udało. Spróbuj jeszcze raz.",
               "en": "Sorry, that did not work. Please try again."},
    "busy": {"de": "Ich bin gerade zu beschäftigt. Versuch es bitte gleich noch einmal.",
             "pl": "Jestem teraz zajęty. Spróbuj za chwilę.",
             "en": "I am too busy right now. Please try again in a moment."},
    "bye": {"de": "Die Zeit für diesen Anruf ist um. Tschüss!",
            "pl": "Czas na tę rozmowę minął. Do usłyszenia!",
            "en": "The time for this call is up. Goodbye!"},
}
# Whisper's well-known inventions on noise and silence (subtitle credits, a farewell to the
# viewers): never a question.
INVENTIONS = ("untertitel", "subtitles", "napisy", "thank you for watching", "thanks for watching",
              "vielen dank fürs zuschauen", "dziękuję za uwagę", "amara.org", "copyright")


# What a listener says while the bot talks: no question, the bot goes on.
BACKCHANNELS = {"mhm", "mhmm", "mm", "hm", "hmm", "aha", "ah", "oh", "okay", "ok", "ja", "jo", "jep", "genau",
                "yes", "yeah", "yep", "right", "sure", "tak", "dobrze", "aha aha", "uh huh", "mhm mhm"}


def backchannel(text):
    """Whether a transcript is only a listener's "mhm", "okay", "ja", "tak"."""
    plain = re.sub(r"[^\w\s]", " ", text.lower())
    return re.sub(r"\s+", " ", plain).strip() in BACKCHANNELS


def invented(text):
    """Whether a transcript is nothing, or one of Whisper's inventions."""
    plain = re.sub(r"[^\w\s.]", "", text.lower()).strip()
    return not re.search(r"\w", plain) or (len(plain) < 60 and plain.startswith(INVENTIONS))


def saying(key, language, **values):
    """A fixed sentence in the language (English when it has none)."""
    texts = SAYINGS[key]
    return texts.get(language, texts["en"]).format(**values)


# --- the signaling server's messages ---

def hello(secret, backend):
    """The hello of an internal client: a random and its HMAC with the internal secret."""
    random = secrets.token_hex(32)
    token = hmac.new(secret.encode(), random.encode(), hashlib.sha256).hexdigest()
    return {"type": "hello", "hello": {"version": "2.0", "features": ["internal-incall"],
                                       "auth": {"type": "internal", "params": {"random": random, "token": token, "backend": backend}}}}


def in_call(flags):
    """The internal client's own call flags (before joining: the browsers subscribe to a
    session that is new to them and has audio at that moment)."""
    return {"type": "internal", "internal": {"type": "incall", "incall": {"incall": flags}}}


def join(token, session):
    return {"type": "room", "room": {"roomid": token, "sessionid": session}}


def to_session(session, data):
    return {"type": "message", "message": {"recipient": {"type": "session", "sessionid": session}, "data": data}}


def websocket_url(server):
    """The signaling server's WebSocket address from Talk's setting (https://host/ or wss://host/spreed)."""
    url = server.strip()
    if url.startswith("https://"):
        url = "wss://" + url[8:]
    elif url.startswith("http://"):
        url = "ws://" + url[7:]
    url = url.rstrip("/")
    return url if url.endswith("/spreed") else url + "/spreed"


def ice_servers(settings):
    """STUN and TURN of Talk's signaling settings (the person's, with fresh TURN credentials)."""
    from aiortc import RTCIceServer  # pylint: disable=import-outside-toplevel

    servers = []
    for stun in settings.get("stunservers") or []:
        urls = [u if u.startswith("stun") else "stun:" + u for u in stun.get("urls") or []]
        if urls:
            servers.append(RTCIceServer(urls=urls))
    for turn in settings.get("turnservers") or []:
        urls = [u for u in turn.get("urls") or [] if u.startswith(("turn:", "turns:"))]
        if urls:
            servers.append(RTCIceServer(urls=urls, username=turn.get("username"), credential=turn.get("credential")))
    return servers


def people(users, own, internal=False):
    """The sessions of people in the call, with audio, from a participants update: not the
    internal clients (the bot itself, a recording server; internal: True for a test, whose
    caller is one) nor virtual ones (a phone)."""
    found = {}
    for user in users:
        session = user.get("sessionId") or user.get("sessionid")
        if not session or session == own or (user.get("internal") and not internal) or user.get("virtual"):
            continue
        found[session] = int(user.get("inCall") or 0)
    return found


# --- audio ---

class Heard(collections.namedtuple("Heard", "ended began confirmed noise")):
    """What a piece of audio held: the utterances that ended in it; whether speech began
    (pause), was confirmed as speech (CALL_BARGE_IN_MS of it: barge-in), or ended as noise."""


class Segmenter:
    """Cuts 16 kHz mono PCM into utterances by voice activity (is_speech of 30 ms frames):
    one starts after START voiced frames of the last WINDOW, with PREROLL frames before it,
    and ends after END_MS of silence or at MAX_SECONDS; with less than MIN_SECONDS of voice
    it was noise (a cough, a door). It is confirmed once it has confirm_ms of voice (0:
    never)."""

    START, WINDOW, PREROLL = 4, 8, 10
    END_MS = 800
    MIN_SECONDS = 0.5
    MAX_SECONDS = 30

    def __init__(self, is_speech, confirm_ms=None):
        self.is_speech = is_speech
        confirm_ms = BARGE_IN_MS if confirm_ms is None else confirm_ms
        self.confirm = -(-confirm_ms // VAD_FRAME_MS) if confirm_ms > 0 else 0
        self.buffer = b""
        self.recent = collections.deque(maxlen=self.WINDOW)
        self.before = collections.deque(maxlen=self.PREROLL)
        self.speech = None
        self.voiced = 0
        self.silent = 0
        self.confirmed = False

    def feed(self, pcm):
        """What this audio held (Heard)."""
        self.buffer += pcm
        ended, began, confirmed, noise = [], False, False, False
        while len(self.buffer) >= VAD_FRAME_BYTES:
            frame, self.buffer = self.buffer[:VAD_FRAME_BYTES], self.buffer[VAD_FRAME_BYTES:]
            voiced = self.is_speech(frame)
            if self.speech is None:
                self.before.append(frame)
                self.recent.append(voiced)
                if sum(self.recent) >= self.START:
                    self.speech = bytearray(b"".join(self.before))
                    self.voiced = sum(self.recent)
                    self.silent = 0
                    self.confirmed = False
                    began = True
                if self.speech is None:
                    continue
            else:
                self.speech += frame
                self.voiced += voiced
                self.silent = 0 if voiced else self.silent + VAD_FRAME_MS
            if self.confirm and not self.confirmed and self.voiced >= self.confirm:
                self.confirmed = confirmed = True
            if self.silent >= self.END_MS or len(self.speech) >= self.MAX_SECONDS * VAD_RATE * 2:
                if self.voiced * VAD_FRAME_MS >= self.MIN_SECONDS * 1000:
                    ended.append(bytes(self.speech))
                else:
                    noise = True
                self.speech = None
                self.voiced = 0
                self.recent.clear()
                self.before.clear()
        return Heard(ended, began, confirmed, noise)


def rms(pcm):
    """The level of 16-bit PCM: its root mean square (0 to 32768)."""
    import numpy as np  # pylint: disable=import-outside-toplevel

    if len(pcm) < 2:
        return 0.0
    samples = np.frombuffer(pcm[: len(pcm) // 2 * 2], dtype=np.int16).astype(np.float32)
    return float(np.sqrt(np.mean(samples * samples)))


class Speech:  # pylint: disable=too-many-instance-attributes
    """What the bot says, as 48 kHz mono 16-bit PCM, handed out in 20 ms frames. Each clear
    (the person speaking over it) starts a new generation: what was made for an older one,
    the rest of an answer spoken sentence by sentence, is no longer said. While anyone pauses
    it (a sound that may be speech), it hands out silence and keeps the rest.

    It also keeps what the echo guard and the log need: the level of what went out lately,
    when the last part began to play, the parts of the answer that began, the frames of
    silence while parts were still being made (gaps) and the track's largest lateness."""

    def __init__(self, clock=time.monotonic):
        self.clock = clock
        self.lock = threading.Lock()
        self.pcm = bytearray()
        self.generation = 0
        self.pausers = set()
        self.queued = 0  # bytes queued, ever
        self.sent = 0  # bytes handed out, ever
        self.starts = collections.deque()  # where the parts begin (in bytes queued)
        self.levels = collections.deque(maxlen=int(ECHO_SECONDS * 1000) // 20 + 1)  # (time, level) of what went out
        self.part_started = float("-inf")
        self.parts_started = 0
        self.answer_started = 0.0  # when the answer's first part began to play
        self.pending = False  # parts of the answer still being made
        self.gaps = 0
        self.late = 0.0

    def say(self, pcm, generation=None):
        """Queues the PCM; not when it was made for an earlier generation. Whether it was.
        PCM of a generation is a part of an answer (its start counts)."""
        with self.lock:
            if generation is not None and generation != self.generation:
                return False
            if generation is not None:
                self.starts.append(self.queued)
            self.pcm += pcm
            self.queued += len(pcm)
            return True

    def clear(self, resume=False):
        with self.lock:
            self.sent += len(self.pcm)
            self.pcm.clear()
            self.starts.clear()
            self.generation += 1
            if resume:
                self.pausers.clear()

    def pause(self, key):
        with self.lock:
            self.pausers.add(key)

    def resume(self, key):
        with self.lock:
            self.pausers.discard(key)

    def speaking(self):
        with self.lock:
            return len(self.pcm) > 0

    def unsaid(self):
        """Seconds of speech still queued."""
        with self.lock:
            return len(self.pcm) / 2 / SAMPLE_RATE

    def begin(self):
        """A new answer: its counters from zero."""
        with self.lock:
            self.parts_started = 0
            self.gaps = 0
            self.late = 0.0

    def lateness(self, seconds):
        with self.lock:
            self.late = max(self.late, seconds)

    def level(self, now=None):
        """The loudest of what went out in the last ECHO_SECONDS (0: silence)."""
        now = self.clock() if now is None else now
        with self.lock:
            return max((level for at, level in self.levels if now - at <= ECHO_SECONDS), default=0.0)

    def frame(self):
        """The next 20 ms: speech, else silence."""
        size = FRAME_SAMPLES * 2
        now = self.clock()
        with self.lock:
            if self.pausers:
                chunk = b""
            else:
                chunk = bytes(self.pcm[:size])
                del self.pcm[:size]
                if not chunk and self.pending:
                    self.gaps += 1
                while chunk and self.starts and self.starts[0] < self.sent + len(chunk):
                    self.starts.popleft()
                    self.part_started = now
                    self.parts_started += 1
                    if self.parts_started == 1:
                        self.answer_started = now
                self.sent += len(chunk)
        level = rms(chunk) if chunk else 0.0
        with self.lock:
            self.levels.append((now, level))
        return chunk + b"\x00" * (size - len(chunk))


def tone(notes, volume):
    """A soft tone as 48 kHz mono PCM: notes of (frequency in Hz, milliseconds) one after the
    other, each faded in and out (no click), at a volume of 0 to 1 (full scale)."""
    import numpy as np  # pylint: disable=import-outside-toplevel

    parts = []
    for frequency, ms in notes:
        count = SAMPLE_RATE * ms // 1000
        t = np.arange(count) / SAMPLE_RATE
        fade = min(count // 2, SAMPLE_RATE * 15 // 1000)
        envelope = np.ones(count)
        ramp = 0.5 - 0.5 * np.cos(np.linspace(0, np.pi, fade))
        envelope[:fade], envelope[count - fade:] = ramp, ramp[::-1]
        parts.append(np.sin(2 * np.pi * frequency * t) * envelope)
    return (np.concatenate(parts) * volume * 32767).astype(np.int16).tobytes()


def cues():
    """The bot's tones: "heard" (two rising notes, the question is taken) and "waiting" (one
    low, quieter note, the answer is still coming). Quieter than speech, short."""
    return {"heard": tone([(660, 70), (880, 90)], 0.12), "waiting": tone([(440, 120)], 0.06)}


def sentences(text):
    """An answer cut into what is spoken in one go: its first sentence alone (heard as soon
    as it is made), the rest in parts of at least 80 characters."""
    found = [part.strip() for part in re.split(r"(?<=[.!?…])\s+", text) if part.strip()]
    if not found:
        return []
    parts = [found[0]]
    current = ""
    for sentence in found[1:]:
        current = (current + " " + sentence).strip()
        if len(current) >= 80:
            parts.append(current)
            current = ""
    return parts + ([current] if current else [])


def speech_track(speech):
    """An aiortc audio track that plays the Speech, in real time."""
    from aiortc import MediaStreamTrack  # pylint: disable=import-outside-toplevel
    from av import AudioFrame  # pylint: disable=import-outside-toplevel

    class Track(MediaStreamTrack):
        kind = "audio"

        def __init__(self):
            super().__init__()
            self.start = None
            self.pts = 0

        async def recv(self):
            if self.start is None:
                self.start = time.monotonic()
            wait = self.start + self.pts / SAMPLE_RATE - time.monotonic()
            if wait > 0:
                await asyncio.sleep(wait)
            else:
                speech.lateness(-wait)
                if -wait > LATE_SECONDS:
                    # Woken late (a busy loop): the time stamps skip ahead to now, no burst of
                    # frames the browser would drop; what is queued is still said.
                    self.pts += int(-wait * SAMPLE_RATE) // FRAME_SAMPLES * FRAME_SAMPLES
            frame = AudioFrame(format="s16", layout="mono", samples=FRAME_SAMPLES)
            frame.planes[0].update(speech.frame())
            frame.sample_rate = SAMPLE_RATE
            frame.pts = self.pts
            frame.time_base = fractions.Fraction(1, SAMPLE_RATE)
            self.pts += FRAME_SAMPLES
            return frame

    return Track()


def resampler(rate, layout="mono"):
    """A function from av.AudioFrames to 16-bit PCM bytes at the rate."""
    import av  # pylint: disable=import-outside-toplevel

    convert = av.AudioResampler(format="s16", layout=layout, rate=rate)

    def run(frame):
        return b"".join(bytes(out.planes[0])[: out.samples * 2] for out in convert.resample(frame))

    return run


def to_48k(pcm, rate):
    """Mono 16-bit PCM at a rate (Piper's 22 050 Hz) as 48 kHz."""
    import numpy as np  # pylint: disable=import-outside-toplevel

    if rate == SAMPLE_RATE or not pcm:
        return pcm
    samples = np.frombuffer(pcm, dtype=np.int16).astype(np.float32)
    count = int(len(samples) * SAMPLE_RATE / rate)
    resampled = np.interp(np.linspace(0, len(samples) - 1, count), np.arange(len(samples)), samples)
    return np.clip(resampled, -32768, 32767).astype(np.int16).tobytes()


def spoken(answer):
    """An answer as it is said: no Markdown, code, links or citation marks (the scenario asks
    for none; models write some anyway)."""
    text = re.sub(r"```.*?```", " ", answer, flags=re.S)
    text = re.sub(r"!\[[^\]]*\]\([^)]*\)", " ", text)
    text = re.sub(r"\[([^\]]+)\]\([^)]*\)", r"\1", text)
    text = re.sub(r"(?:https?://|www\.)\S+", " ", text)
    text = re.sub(r"\[\^?\d+(?:\s*[,–-]\s*\d+)*\]", "", text)
    text = re.sub(r"`([^`]*)`", r"\1", text)
    text = re.sub(r"^\s{0,3}(#{1,6}|>+)\s*", "", text, flags=re.M)
    text = re.sub(r"^\s*(?:[-*+•]|\d+[.)])\s+", "", text, flags=re.M)
    text = re.sub(r"(\*\*|__|\*|_|~~)(\S(?:.*?\S)?)\1", r"\2", text)
    text = re.sub(r"\s+", " ", text)
    # What was taken out leaves no space before a mark.
    return re.sub(r"\s+([.,!?;:…])", r"\1", text).strip()


# --- a call ---

class Hearing:  # pylint: disable=too-few-public-methods
    """One person's audio in a call (16 kHz PCM): their utterances go to the call's queue, with
    what the bot was doing when each began. A sound while the bot talks pauses it; confirmed
    speech stops it (Call.interrupted); one that ends as noise lets it go on. An utterance that
    ends while it still holds the bot (CALL_BARGE_IN_MS over MIN_SECONDS) is decided by what it
    says (Call.answer). While the bot plays, a frame below its own level by the echo guard's
    margin is its echo, not speech."""

    def __init__(self, call, session, is_speech):
        self.call = call
        self.session = session
        self.segmenter = Segmenter(lambda frame: is_speech(frame) and not call.echo(frame))
        self.count = 0
        self.key = None
        self.during = False
        self.holding = False

    def feed(self, pcm):
        call, speech = self.call, self.call.speech
        heard = self.segmenter.feed(pcm)
        if heard.began:
            self.count += 1
            self.key = "%s#%d" % (self.session, self.count)
            talking = speech.speaking() or speech.pending
            self.during = talking or speech.level() > 0
            self.holding = BARGE_IN_MS > 0 and talking
            if self.holding:
                speech.pause(self.key)
        if heard.confirmed and self.holding:
            call.interrupted(self.session)
            self.release()
        if heard.noise and self.holding:
            call.log("went on: a short sound from %s" % self.session[:6])
            self.release()
        for utterance in heard.ended:
            call.utterances.put_nowait((utterance, call.clock(), {"session": self.session, "during": self.during,
                                                                  "key": self.key if self.holding else None}))
            self.holding = False  # Call.answer lets it go
            call.cue("heard")

    def release(self):
        if self.holding:
            self.call.speech.resume(self.key)
            self.holding = False


class Call:  # pylint: disable=too-many-instance-attributes
    """The bot in one call. ask, transcribe and speak are the work outside the call:

        ask(text) -> answer text (raises AskError with a SAYINGS key)
        transcribe(pcm16k, fallback language) -> (text, language)
        speak(text, language) -> 48 kHz mono PCM
        settings() -> Talk's signaling settings for the person (server, STUN, TURN)
    """

    # A test's caller is an internal client too (tests/voice/call_e2e.py).
    hear_internal = False

    def __init__(self, token, params, ask, transcribe, speak, settings, connect=None):
        self.token = token
        self.secret = params["secret"]
        self.backend = params["backend"]
        self.language = params.get("language") if params.get("language") in LANGUAGES else "en"
        self.caller = params.get("name", "")
        self.bot = params.get("bot") or "AI"
        self.ask, self.transcribe, self.speak, self.settings = ask, transcribe, speak, settings
        self.connect = connect
        self.ws = None
        self.session = None
        self.clock = time.monotonic
        self.speech = Speech()
        self.said = collections.deque(maxlen=64)  # (time, part) the bot said lately
        self.parts = 0  # parts of the answer being said
        self.config = None
        self.publisher = None
        self.subscribers = {}
        self.present = {}
        self.utterances = asyncio.Queue()
        self.stopped = asyncio.Event()
        self.seen_anyone = False
        self.alone_since = time.monotonic()
        self.cues = cues() if CUES else {}
        self.log = lambda message: print("call %s: %s" % (token[:6], message), flush=True)

    # The connection.

    async def send(self, message):
        await self.ws.send(json.dumps(message))

    async def run(self):
        """Joins, takes part until the call is over for it, leaves; never raises."""
        try:
            await self._run()
        except Exception as e:  # pylint: disable=broad-except
            self.log("ended by %s: %s" % (type(e).__name__, e))
        finally:
            await self._close()

    async def _run(self):
        from aiortc import RTCConfiguration  # pylint: disable=import-outside-toplevel

        settings = await asyncio.get_running_loop().run_in_executor(None, self.settings)
        self.config = RTCConfiguration(iceServers=ice_servers(settings))
        connect = self.connect
        if connect is None:
            import websockets  # pylint: disable=import-outside-toplevel

            connect = websockets.connect
        self.ws = await connect(websocket_url(str(settings.get("server") or "")), max_size=2**22)
        await self.send(hello(self.secret, self.backend))
        while self.session is None:
            message = json.loads(await asyncio.wait_for(self.ws.recv(), 15))
            if message.get("type") == "error":
                raise RuntimeError("signaling: %s" % message.get("error"))
            if message.get("type") == "hello":
                self.session = message["hello"]["sessionid"]
        await self.send(in_call(IN_CALL | WITH_AUDIO))
        await self.send(join(self.token, self.session))
        await self.publish()
        self.log("joined")
        tasks = [asyncio.ensure_future(self.receive()), asyncio.ensure_future(self.think()), asyncio.ensure_future(self.watch())]
        name = (" " + self.caller.split()[0]) if self.caller.strip() else ""
        await self.say(saying("hello", self.language, name=name, bot=self.bot), self.language)
        await self.stopped.wait()
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)

    async def _close(self):
        for pc in list(self.subscribers.values()) + ([self.publisher] if self.publisher else []):
            try:
                await pc.close()
            except Exception:  # pylint: disable=broad-except
                pass
        if self.ws is not None:
            try:
                await self.send({"type": "bye", "bye": {}})
                await self.ws.close()
            except Exception:  # pylint: disable=broad-except
                pass
        self.log("left")

    def stop(self, why):
        if not self.stopped.is_set():
            self.log("leaving: " + why)
            self.stopped.set()

    async def watch(self):
        """Leaves after MAX_MINUTES (saying so), or when nobody has been in the call for ALONE_SECONDS."""
        started = time.monotonic()
        while not self.stopped.is_set():
            await asyncio.sleep(1)
            if time.monotonic() - started > MAX_MINUTES * 60:
                self.speech.clear(resume=True)
                await self.say(saying("bye", self.language), self.language)
                while self.speech.speaking():
                    await asyncio.sleep(0.2)
                self.stop("time is up")
            elif not self.present and time.monotonic() - self.alone_since > ALONE_SECONDS:
                self.stop("nobody in the call")

    # Media.

    async def publish(self):
        """The bot's audio stream: an offer to its own session, which Janus answers."""
        from aiortc import RTCPeerConnection  # pylint: disable=import-outside-toplevel

        self.publisher = RTCPeerConnection(self.config)
        self.publisher.addTransceiver(speech_track(self.speech), direction="sendonly")
        await self.publisher.setLocalDescription(await self.publisher.createOffer())
        await self.send(to_session(self.session, {"to": self.session, "type": "offer", "sid": secrets.token_hex(8), "roomType": "video",
                                                  "payload": {"type": "offer", "sdp": self.publisher.localDescription.sdp, "nick": self.bot}}))

    async def subscribe(self, session, sdp, sid):
        """A person's stream offered by Janus: answered for audio alone; its audio heard."""
        from aiortc import RTCPeerConnection, RTCSessionDescription  # pylint: disable=import-outside-toplevel

        old = self.subscribers.pop(session, None)
        if old is not None:
            await old.close()
        pc = RTCPeerConnection(self.config)
        self.subscribers[session] = pc

        @pc.on("track")
        def on_track(track):
            if track.kind == "audio":
                asyncio.ensure_future(self.listen(session, track))

        await pc.setRemoteDescription(RTCSessionDescription(sdp, "offer"))
        for transceiver in pc.getTransceivers():
            transceiver.direction = "recvonly" if transceiver.kind == "audio" else "inactive"
        await pc.setLocalDescription(await pc.createAnswer())
        await self.send(to_session(session, {"to": session, "type": "answer", "sid": sid, "roomType": "video",
                                             "payload": {"type": "answer", "sdp": pc.localDescription.sdp}}))

    async def candidate(self, session, payload):
        from aiortc.sdp import candidate_from_sdp  # pylint: disable=import-outside-toplevel

        pc = self.publisher if session == self.session else self.subscribers.get(session)
        line = (payload.get("candidate") or {}).get("candidate") or ""
        if pc is None or not line:
            return
        candidate = candidate_from_sdp(line.split(":", 1)[1] if line.startswith("candidate:") else line)
        candidate.sdpMid = payload["candidate"].get("sdpMid")
        candidate.sdpMLineIndex = payload["candidate"].get("sdpMLineIndex")
        await pc.addIceCandidate(candidate)

    async def listen(self, session, track):
        """A person's audio, heard (Hearing)."""
        import webrtcvad  # pylint: disable=import-outside-toplevel

        vad = webrtcvad.Vad(2)
        hearing = Hearing(self, session, lambda frame: vad.is_speech(frame, VAD_RATE))
        convert = resampler(VAD_RATE)
        try:
            while not self.stopped.is_set():
                try:
                    frame = await track.recv()
                except Exception:  # pylint: disable=broad-except  # the track ended
                    return
                hearing.feed(convert(frame))
        finally:
            hearing.release()

    def echo(self, frame):
        """Whether 16 kHz PCM is the bot's own voice coming back: while it plays, quieter by
        ECHO_DB than what it sent (SETTLE_DB in the first moments of a part)."""
        if ECHO_DB <= 0:
            return False
        now = self.clock()
        sent = self.speech.level(now)
        if sent <= 0:
            return False
        margin = SETTLE_DB if now - self.speech.part_started < SETTLE_SECONDS else ECHO_DB
        return rms(frame) < sent * 10 ** (-margin / 20)

    def interrupted(self, session):
        """The person speaks over the bot: the rest of the answer is not said."""
        if not self.speech.speaking() and not self.speech.pending:
            return
        self.log("stopped speaking: speech from %s after %.1f s, %.1f s unsaid, parts said %d/%d"
                 % (session[:6], max(0.0, self.clock() - self.speech.answer_started), self.speech.unsaid(), self.speech.parts_started, self.parts))
        self.speech.clear()

    def echoed(self, text):
        """Whether a transcript repeats what the bot said lately (its echo written down)."""
        words = re.findall(r"\w+", text.lower())
        if len(words) < 3:
            return False
        now = self.clock()
        said = set(re.findall(r"\w+", " ".join(part for at, part in self.said if now - at <= ECHO_WORDS_SECONDS).lower()))
        return sum(word in said for word in words) >= 0.6 * len(words)

    # Talking.

    async def say(self, text, language):
        """Says the text, sentence by sentence: the first is heard while the rest is made, the
        next made while one plays (AHEAD). When the person speaks over it, the rest is not
        said. When the first was heard (seconds since the monotonic clock's start), or None."""
        loop = asyncio.get_running_loop()
        generation = self.speech.generation
        parts = sentences(text)
        if not parts:
            return None
        self.speech.begin()
        self.parts = len(parts)
        first = None
        making = [loop.run_in_executor(None, self.speak, part, language) for part in parts[: AHEAD + 1]]
        try:
            for i, part in enumerate(parts):
                pcm = await making[i]
                if i + AHEAD + 1 < len(parts):
                    making.append(loop.run_in_executor(None, self.speak, parts[i + AHEAD + 1], language))
                if not self.speech.say(pcm, generation):
                    break
                self.said.append((self.clock(), part))
                if first is None:
                    first = self.clock()
                self.speech.pending = i + 1 < len(parts)
        finally:
            self.speech.pending = False
            for work in making:
                work.cancel()
        if first is not None:
            asyncio.ensure_future(self.report(generation))
        return first

    async def report(self, generation):
        """Once the answer is said: its parts, gaps and the track's lateness, in the log."""
        while self.speech.generation == generation and self.speech.speaking():
            await asyncio.sleep(0.1)
        if self.speech.generation == generation:
            self.log("said %d/%d parts, gaps %.1f s, late up to %d ms"
                     % (self.speech.parts_started, self.parts, self.speech.gaps * FRAME_SAMPLES / SAMPLE_RATE, self.speech.late * 1000))

    def cue(self, name):
        """Plays a tone, unless the bot is speaking (or the tones are off)."""
        if name in self.cues and not self.speech.speaking():
            self.speech.say(self.cues[name])

    async def think(self):
        """Each utterance written down, asked and answered, one after the other; what was said
        meanwhile goes with the next question. While the answer comes: "one moment" from
        THINKING_SECONDS after the person stopped, then a soft tick every PULSE_SECONDS."""
        while True:
            utterance, ended, about = await self.utterances.get()
            work = asyncio.ensure_future(self.answer(utterance, ended, about))
            await self.wait_for(work, ended)
            answer, language, timings = await work
            if answer:
                first = await self.say(answer, language)
                if timings and first is not None:
                    self.log(timings + ", first word after %.1f s" % (first - ended))

    async def wait_for(self, work, ended):
        """Until the work is done: "one moment" once it takes THINKING_SECONDS since the
        person stopped, then the waiting tone every PULSE_SECONDS."""
        said = False
        while True:
            timeout = max(0.0, ended + THINKING_SECONDS - self.clock()) if not said else PULSE_SECONDS
            done, _ = await asyncio.wait({work}, timeout=timeout)
            if done:
                return
            if not said:
                await self.say(saying("thinking", self.language), self.language)
                said = True
            else:
                self.cue("waiting")

    async def answer(self, utterance, ended, about=None):
        """(the answer as spoken, its language, the timings for the log) of an utterance and
        of those that came meanwhile; no answer for Whisper's inventions, nor for what came
        while the bot talked and is only a listener's "mhm" or its own words heard back. An
        utterance that still holds the bot (paused) stops it when it is a question, else lets
        it go on."""
        loop = asyncio.get_running_loop()
        items = [(utterance, about or {})]
        while not self.utterances.empty():
            more, _, more_about = self.utterances.get_nowait()
            items.append((more, more_about or {}))
        kept, language = [], None
        try:
            for pcm, heard in items:
                text, found = await loop.run_in_executor(None, self.transcribe, pcm, self.language)
                why = "" if not heard.get("during") else "a listener's sound" if backchannel(text) else "the bot's own words" if self.echoed(text) else ""
                if invented(text) or why:
                    if why:
                        self.log("no question: %d characters, %s" % (len(text), why))
                    continue
                kept.append((text, heard))
                language = language or found
            if any(heard.get("key") for _, heard in kept):
                self.interrupted(next(heard["session"] for _, heard in kept if heard.get("key")))
        finally:
            for _, heard in items:
                if heard.get("key"):
                    self.speech.resume(heard["key"])
        text = " ".join(text for text, _ in kept).strip()
        written = self.clock()
        if not text:
            return "", self.language, ""
        language = language if language in LANGUAGES else self.language
        self.language = language
        self.log("heard %d characters (%s)" % (len(text), language))
        try:
            answer = spoken(await loop.run_in_executor(None, self.ask, text))
        except AskError as e:
            answer = saying(e.key, language)
        except Exception as e:  # pylint: disable=broad-except
            self.log("no answer: %s: %s" % (type(e).__name__, e))
            answer = saying("failed", language)
        timings = "written down in %.1f s, answered in %.1f s" % (written - ended, self.clock() - written)
        return answer, language, timings

    # The signaling server's messages.

    async def receive(self):
        while True:
            message = json.loads(await self.ws.recv())
            kind = message.get("type")
            if kind == "message":
                await self.message(message["message"])
            elif kind == "event":
                await self.event(message["event"])
            elif kind == "bye":
                self.stop("the signaling server said bye")
            elif kind == "error":
                self.log("signaling error: %s" % message.get("error"))

    async def message(self, message):
        data = message.get("data") or {}
        sender = (message.get("sender") or {}).get("sessionid") or data.get("from")
        kind = data.get("type")
        if kind == "answer" and sender == self.session and self.publisher is not None:
            from aiortc import RTCSessionDescription  # pylint: disable=import-outside-toplevel

            await self.publisher.setRemoteDescription(RTCSessionDescription(data["payload"]["sdp"], "answer"))
        elif kind == "offer" and sender in self.present:
            await self.subscribe(sender, data["payload"]["sdp"], data.get("sid"))
        elif kind == "candidate":
            await self.candidate(sender, data.get("payload") or {})

    async def event(self, event):
        if event.get("target") == "participants" and event.get("type") == "update":
            update = event.get("update") or {}
            if update.get("all") and int(update.get("incall") or 0) == 0:
                self.stop("the call ended")
                return
            await self.participants(people(update.get("users") or [], self.session, self.hear_internal))
        elif event.get("target") == "room" and event.get("type") == "leave":
            for session in event.get("leave") or []:
                await self.gone(session)

    async def participants(self, changed):
        for session, flags in changed.items():
            if flags & IN_CALL and flags & WITH_AUDIO:
                if session not in self.present:
                    self.present[session] = flags
                    self.seen_anyone = True
                    await self.send(to_session(session, {"type": "requestoffer", "roomType": "video"}))
            else:
                await self.gone(session)

    async def gone(self, session):
        self.present.pop(session, None)
        pc = self.subscribers.pop(session, None)
        if pc is not None:
            await pc.close()
        if not self.present:
            self.alone_since = time.monotonic()


class AskError(Exception):
    """An answer that did not come, with the SAYINGS key the bot says instead."""

    def __init__(self, key, detail=""):
        super().__init__(detail or key)
        self.key = key


class Calls:
    """The calls the bot is in: an asyncio loop in a thread of its own; join and leave come
    from the HTTP server's threads."""

    def __init__(self, factory):
        self.factory = factory
        self.loop = asyncio.new_event_loop()
        self.calls = {}
        threading.Thread(target=self.loop.run_forever, daemon=True, name="calls").start()

    def join(self, params):
        """'' when the bot joins (or is there already); else why not."""
        token = str(params.get("token") or "")
        if not re.fullmatch(r"[a-z0-9]{4,32}", token) or not params.get("secret") or not params.get("backend"):
            return "bad-request"
        if token in self.calls:
            return ""
        if len(self.calls) >= MAX_ACTIVE:
            return "busy"
        call = self.factory(token, params)
        self.calls[token] = call

        async def run():
            try:
                await call.run()
            finally:
                self.calls.pop(token, None)

        asyncio.run_coroutine_threadsafe(run(), self.loop)
        return ""

    def leave(self, token):
        call = self.calls.get(token)
        if call is not None:
            self.loop.call_soon_threadsafe(call.stop, "asked to leave")


class Whisper:
    """Speech to text on the CPU: faster-whisper with the model in the image (WHISPER_DIR),
    loaded at the first call and kept. The language is Whisper's guess when it is one of
    LANGUAGES, else the call's."""

    def __init__(self, directory=None, threads=None):
        self.directory = directory or os.environ.get("WHISPER_DIR", "/models/whisper-small")
        self.threads = threads or int(os.environ.get("WHISPER_THREADS", "2"))
        self.model = None
        self.lock = threading.Lock()

    def load(self):
        from faster_whisper import WhisperModel  # pylint: disable=import-outside-toplevel

        with self.lock:
            if self.model is None:
                self.model = WhisperModel(self.directory, device="cpu", compute_type="int8", cpu_threads=self.threads)
            return self.model

    def __call__(self, pcm, fallback="en"):
        """(text, language) of 16 kHz mono 16-bit PCM."""
        import numpy as np  # pylint: disable=import-outside-toplevel

        audio = np.frombuffer(pcm, dtype=np.int16).astype(np.float32) / 32768
        model = self.load()
        with self.lock:  # one at a time: the CPU is the limit anyway
            segments, info = model.transcribe(audio, beam_size=1, condition_on_previous_text=False)
            language = info.language if info.language in LANGUAGES and info.language_probability >= 0.5 else fallback
            if language != info.language:
                segments, info = model.transcribe(audio, beam_size=1, language=language, condition_on_previous_text=False)
            text = " ".join(s.text.strip() for s in segments if s.no_speech_prob < 0.6 or s.avg_logprob > -1.0)
        return text.strip(), language


def talk_settings(ocs, user, token):
    """Talk's signaling settings for the person in the conversation (HPB address, STUN, TURN)."""
    return ocs("GET", "/ocs/v2.php/apps/spreed/api/v3/signaling/settings?token=" + urllib.parse.quote(token), user=user)


def asker(ocs, user, conversation, poll=0.5, timeout=ANSWER_TIMEOUT, bot=""):
    """ask(text): the question through AI in Talk's OCS API as the person (scenario "call"),
    to the bot that took the call (bot: '' the main bot, else a further bot's id), the answer
    when its ticket is done."""
    import urllib.error  # pylint: disable=import-outside-toplevel

    def ask(text):
        try:
            ticket = ocs("POST", "/ocs/v2.php/apps/talk_ai/api/v1/ask", {"scenario": "call", "conversation": conversation, "bot": bot,
                                                                         "messages": [{"role": "user", "text": text}]}, user=user)
        except urllib.error.HTTPError as e:
            raise AskError("busy" if e.code == 429 else "failed", "ask: HTTP %d" % e.code) from e
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            time.sleep(poll)
            result = ocs("GET", "/ocs/v2.php/apps/talk_ai/api/v1/result/" + urllib.parse.quote(ticket["id"]), user=user)
            if result.get("state") == "done":
                return str(result.get("text") or "")
            if result.get("state") == "error":
                raise AskError("busy" if result.get("error") in ("busy", "rate-limited") else "failed", str(result.get("error")))
        raise AskError("failed", "no answer in time")

    return ask


def basic_auth(user, secret):
    """AppAPI's AUTHORIZATION-APP-API value: the person it acts as, and the ExApp's secret."""
    return base64.b64encode(("%s:%s" % (user, secret)).encode()).decode()
