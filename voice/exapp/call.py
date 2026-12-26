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
(voice.py) into the call. A sound while it talks pauses it; when the sound turns out to be
a question, the rest of the answer is dropped (barge-in), else it goes on: a cough, "mhm",
its own words. Its own voice coming back through the person's microphone is not taken for
theirs (Hearing).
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
import functools
import hashlib
import hmac
import json
import math
import os
import re
import secrets
import threading
import time
import unicodedata
import urllib.parse

# Talk's call flags.
IN_CALL = 1
WITH_AUDIO = 2

SAMPLE_RATE = 48000
FRAME_SAMPLES = 960  # 20 ms at 48 kHz: what WebRTC's Opus sends
VAD_RATE = 16000
VAD_FRAME_MS = 30
VAD_FRAME_BYTES = VAD_RATE * VAD_FRAME_MS // 1000 * 2



def setting(name, default, least=None):
    """A number from the environment: the default when it is unset or no (finite) number, at
    least least."""
    try:
        value = float(os.environ.get(name, default))
    except ValueError:
        value = float(default)
    if not math.isfinite(value):
        value = float(default)
    return value if least is None else max(value, least)


MAX_MINUTES = setting("CALL_MAX_MINUTES", 30, 1)
MAX_ACTIVE = int(setting("CALL_MAX_ACTIVE", 2, 1))
# Seconds the bot waits in a call nobody (else) is in, at the start and after the last left.
ALONE_SECONDS = setting("CALL_ALONE_SECONDS", 20, 5)
# Seconds after the person stopped speaking before the bot says it is thinking.
THINKING_SECONDS = setting("CALL_THINKING_SECONDS", 3, 0)
# Seconds between the soft ticks while the answer is still coming, after "one moment".
PULSE_SECONDS = setting("CALL_PULSE_SECONDS", 2.5, 0.5)
# Whether the bot plays its tones: one when it has heard a question, ticks while it waits.
CUES = os.environ.get("CALL_CUES", "1").lower() not in ("0", "false", "no", "off")
ANSWER_TIMEOUT = setting("CALL_ANSWER_TIMEOUT", 180, 1)
# Seconds the bot waits for its goodbye to be heard before it leaves (a dead line plays nothing).
BYE_GRACE = 5.0
# Milliseconds of speech nearly in a row (14 of 16 frames of 30 ms for 400; at most
# MAX_BARGE_IN_MS) that keep the bot paused until the utterance ends; a sound that does not
# get there within HOLD_SECONDS lets it go on. 0: the bot is never paused nor stopped by speech.
MAX_BARGE_IN_MS = 1200
BARGE_IN_MS = min(int(setting("CALL_BARGE_IN_MS", 400)), MAX_BARGE_IN_MS)
HOLD_SECONDS = 1.5
# Seconds of voice that make an utterance while the bot has been quiet for ECHO_SECONDS: a
# short answer ("Ja", "Nein", "Tak", "Yes"); over the bot, Segmenter.MIN_SECONDS.
SHORT_SECONDS = 0.25
# The same words from two sessions within this many seconds are one question (a person on two
# devices); a detected language other than the call's counts from LANGUAGE_WORDS words on.
SAME_SECONDS = 1.0
# What may be left of the bot's own question when a short answer over its end counts.
TAIL_SECONDS = 0.5
# A short sound while the bot is quiet is logged once in this many seconds (typing is many).
NOISE_LOG_SECONDS = 10.0
LANGUAGE_WORDS = 4
# A shorter one changes it only when it asks for a language by name ("Auf Deutsch", "In
# English", "Po polsku"): to that one.
LANGUAGE_NAMES = {"de": ("deutsch", "german", "niemiecku", "niemiecki"), "en": ("english", "englisch", "angielsku", "angielski"),
                  "pl": ("polsku", "polski", "polish", "polnisch")}
# A request: "auf", "in" or "po" before the name, or the name alone with "please"; never in a
# question ("Kannst du Englisch?") nor with a negation ("Nicht auf Englisch!").
# Words a request puts right before the name ("Auf Deutsch", "In English", "Po polsku");
# and words that are one only in their place (request_word): a request verb at the start, also
# with polite words or particles before the name ("Sprich Englisch", "Sprich bitte Englisch",
# "Speak German", "Mów po polsku", not "I speak German"), "to" after "switch", "back", "change"
# or "go" ("Switch to German", not "Talk to German people"), "zu" after "wechsel" ("Wechsel zu
# Englisch"), Polish "na" before a Polish name at the start or after "przejdź", "zmień" or
# "przełącz (się)" ("Na angielski", not "Idę na angielski", not German "Na Englisch"), "bitte"
# with nothing but polite words or "sprechen" after the name ("Bitte Englisch", not "Bitte
# Englisch lernen"). Never a question's verb ("Sprichst du", "Kannst du", "Can you", "Do you").
LANGUAGE_BEFORE = ("auf", "in", "po")
REQUEST_STARTS = {"sprich", "speak", "mów"}
# Words that may stand between such a verb and the name ("Sprich bitte Englisch", "Sprich mal
# Englisch", "Sprich doch Englisch").
PARTICLES = {"mal", "doch"}
TO_AFTER = {"switch", "back", "change", "go", "twitch"}  # "twitch": how Whisper hears "switch"
# After "to", "zu" or Polish "na" and the name comes the end, a mark, a polite word or thanks
# ("Switch to German", "Switch to German, it is easier", "Przełącz na angielski"); after
# "switch", "change", "wechsle" or "wechsel" also a word of TO_GOES_ON ("Switch to German from
# now on"); never a noun ("Change to German food", "Wechsel zu Englisch Leistungskurs",
# "Przełącz na niemiecki kanał"). After TO_ALONE, "zurück", "wróć" and "wróćmy" (but "back"
# after "switch" or "change"), only polite words and thanks, up to the end ("Twitch to German,
# thank you"; not "Go to German, then lunch", "Back to German, we had a test today").
TO_ALONE = {"go", "twitch", "back"}
TO_GOES_ON = {"from", "again", "for", "with", "instead", "then", "language", "so", "because", "ab", "wieder", "od"}
ZU_AFTER = {"wechsle", "wechsel", "zurück"}  # "Wechsel zu Englisch", as Whisper writes it
NA_AFTER = {"przejdź", "przejdźmy", "zmień", "przełącz", "przełączmy", "wróć", "wróćmy"}
POLISH_NAMES = {"angielski", "angielsku", "polski", "polsku", "niemiecki", "niemiecku"}
POLITE = {"please", "bitte", "proszę", "now", "jetzt", "teraz"}
THANKS = {"thanks", "thank", "you", "danke", "dziękuję"}
# Verbs that may follow the name in "Bitte Englisch sprechen" (not "Bitte Englisch lernen").
INFINITIVES = {"sprechen", "reden", "antworten"}
# A negation right before the name, or before the word that asks for it ("Nicht auf
# Englisch", "No German"), blocks it; one set apart by a mark ("No, in English!", "Nie. Po
# polsku!") is a correction. One right after the name blocks it too ("Deutsch nicht", "English,
# no thanks", "Deutsch, nein"), unless it is another name's ("Deutsch, nicht Englisch!").
NEGATIONS = {"nicht", "kein", "keine", "no", "not", "nie", "bez", "never"}
AFTER_NEGATIONS = NEGATIONS | {"nein"}
CORRECTIONS = {"nein", "no", "nie"}
SEPARATORS = ",;:–—-.!"
# A longer utterance asks for a language when it begins with a request ("Antworte bitte auf
# Englisch", "Please answer in German", "Odpowiadaj po polsku"): LANGUAGE_REQUEST_WORDS at most.
REQUEST_VERBS = {"antworte", "antwortet", "sprich", "sprechen", "rede", "wechsle", "answer", "speak", "talk", "reply", "respond", "switch",
                 "continue", "mów", "mówmy", "odpowiadaj", "odpowiedz", "przejdź", "przejdźmy"}
# Words that begin a longer request only with "to", "zu", "na" (or "back", "się") and polite
# words up to the name ("Go back to German, please", "Zurück zu Englisch, bitte", "Zmień na
# angielski, proszę"), never otherwise ("Back then I learned it in German", "Twitch streams in
# German", "Wróć do domu, po angielsku mówimy").
CONNECTED = {"twitch", "change", "go", "back", "wechsel", "zurück", "zmień", "przełącz", "przełączmy", "wróć", "wróćmy"}
CONNECTORS = {"back", "to", "zu", "na", "się"}
# A negation set apart after a requested name that begins another clause does not refuse it
# only with a degree word after it ("Sprich Englisch, nicht so schnell", "not too fast", "nie
# tak szybko"); any other does ("Sprich Englisch, nein, lieber nicht", "Switch to German, not
# yet").
DEGREE = {"so", "too", "zu", "tak", "zbyt"}
# A negation next to one of these at the end puts the request off ("Switch to German, but not
# now", "Sprich Englisch, noch nicht"; not "Sprich Englisch, Oma versteht noch nicht alles").
LATER = {"now", "yet", "today", "jetzt", "noch", "heute", "teraz", "jeszcze", "dziś"}
LANGUAGE_REQUEST_WORDS = 8
ALL_NAMES = {name for names in LANGUAGE_NAMES.values() for name in names}


def asked_question(text):
    """Whether a transcript ends as a question ("?", also "?…", "? ." )."""
    return text.rstrip(" .!…").endswith("?")


def request_word(tokens, i):
    """Whether the word before the name at i asks for it (see LANGUAGE_BEFORE)."""
    if i == 0:
        return False
    word, earlier = tokens[i - 1], tokens[:i - 1]
    words_before = [t for t in earlier if t not in SEPARATORS]
    if word in LANGUAGE_BEFORE:
        return True
    k = i - 1
    while k > 0 and tokens[k] in POLITE | PARTICLES:  # "Sprich bitte Englisch", "Sprich mal Englisch"
        k -= 1
    if tokens[k] in REQUEST_STARTS:
        return all(t in POLITE for t in tokens[:k] if t not in SEPARATORS)
    while words_before and words_before[-1] in POLITE:  # "Przejdźmy teraz na angielski"
        words_before.pop()
    after = [t for t in tokens[i + 1:] if t not in SEPARATORS]
    if word in ("to", "zu"):
        verbs = TO_AFTER if word == "to" else ZU_AFTER
        if not words_before or words_before[-1] not in verbs:
            return False
        verb = words_before[-1]
        if verb in TO_ALONE | {"zurück"} and not (verb == "back" and len(words_before) > 1 and words_before[-2] in TO_AFTER - TO_ALONE):
            return all(t in POLITE | THANKS for t in after)  # not "Go to German, then lunch" ("Switch back to German, …" may go on)
        goes_on = POLITE | THANKS | set(SEPARATORS) | TO_GOES_ON
        if i + 2 < len(tokens) and tokens[i + 1] == "language" and tokens[i + 2] not in POLITE | THANKS | set(SEPARATORS):
            return False  # "German language" as a noun's adjective: "Change to German language books"
        return i + 1 == len(tokens) or tokens[i + 1] in goes_on
    if words_before and words_before[-1] == "się":  # "Przełącz się na angielski"
        words_before.pop()
    if word == "na":
        if tokens[i] not in POLISH_NAMES or (words_before and words_before[-1] not in NA_AFTER):
            return False
        if words_before and words_before[-1] in {"wróć", "wróćmy"}:  # not "Wróć na angielski, bo się spóźnisz"
            return all(t in POLITE | THANKS for t in after)
        return i + 1 == len(tokens) or tokens[i + 1] in POLITE | THANKS | set(SEPARATORS)  # not "Przełącz na niemiecki kanał"
    if word == "bitte":
        return all(t in POLITE | THANKS | INFINITIVES for t in after)
    return False


def negated_after(tokens, i, asking=False):
    """Whether a negation right after the name at i (within two tokens) refuses it; not one
    that stands before another name ("Deutsch, nicht Englisch!", "English, not German."), nor,
    when the name is asked for, one set apart with a degree word after it (DEGREE: "Sprich
    Englisch, nicht so schnell"; but "Auf Englisch, nein danke" and "Sprich Englisch, nein,
    lieber nicht" refuse it). A negation next to a word of LATER at the end refuses it
    too ("Switch to German, but not now")."""
    end = tokens[i + 1:]
    while end and end[-1] in set(SEPARATORS) | THANKS | {"please", "bitte", "proszę"}:
        end = end[:-1]
    pair = set(end[-2:])  # at the end: "but not now", "noch nicht", not "noch nicht alles"
    if len(end) >= 2 and pair & LATER and pair & AFTER_NEGATIONS:
        if len(end) < 3 or end[-3] not in ALL_NAMES:  # not "Sprich Englisch, Deutsch noch nicht"
            return True
    for k in range(i + 1, min(i + 3, len(tokens))):
        if tokens[k] in AFTER_NEGATIONS:
            later = [t for t in tokens[k + 1:k + 3] if t not in LANGUAGE_BEFORE]
            if later and later[0] in ALL_NAMES:
                return False
            clause = [t for t in tokens[k + 1:] if t not in SEPARATORS]
            degree = tokens[k] in {"not", "nicht", "nie"} and k + 2 < len(tokens) and tokens[k + 1] in DEGREE and tokens[k + 2] not in SEPARATORS
            other_clause = degree and not any(t in ALL_NAMES for t in clause)
            return not (asking and tokens[k - 1] in SEPARATORS and other_clause)  # not "…, no wait, English"
    return False


def language_asked(text, found=None):
    """The language a short utterance asks for, or None: a word that asks for it right before
    its name (request_word), or the name alone with "please" ("Auf Deutsch, bitte", "Po
    polsku", "Sprich Englisch", "English, please"); or the one language it names when Whisper
    heard it in that language too ("Englisch ist schön" in German stays German). Never a
    question ("Kannst du Englisch?"), nor a name with a negation right before or right after it
    ("Nicht auf Englisch!", "No German, please.", "Deutsch nicht"). Hesitation dots ("Nicht...
    auf Englisch") are no separator."""
    if asked_question(text):
        return None
    plain = re.sub(r"\.{2,}", " ", unicodedata.normalize("NFC", text).lower())
    tokens = re.findall(r"[^\W_]+|[%s]" % re.escape(SEPARATORS), plain)
    named, requested = set(), set()
    for i, token in enumerate(tokens):
        for code, names in LANGUAGE_NAMES.items():
            if token not in names:
                continue
            asking = request_word(tokens, i)
            before = i - 1 - asking
            if before >= 0 and tokens[before] in NEGATIONS or negated_after(tokens, i, asking):
                continue  # "nicht auf Englisch", "no German", "Deutsch nicht"
            named.add(code)
            rest = [t for t in tokens[i + 1:] if t not in SEPARATORS]
            if rest and rest[0] in NEGATIONS:  # "German, not English": the other name is no reason
                other = [t for t in rest[1:3] if t not in LANGUAGE_BEFORE]
                if other and other[0] in ALL_NAMES:
                    rest = rest[rest.index(other[0]) + 1:]
            corrected = i > 1 and tokens[i - 1] in SEPARATORS and tokens[i - 2] in CORRECTIONS  # "Nein, Englisch!"
            if asking or corrected or (i == 0 and set(rest) <= POLITE):
                requested.add(code)
    if len(requested) == 1:
        return requested.pop()
    return found if len(named) == 1 and found in named else None


def language_requested(text):
    """The language a longer utterance that begins with a request asks for ("Antworte bitte auf
    Englisch"), or None."""
    said = words(text)
    start = 1 if said and said[0] in POLITE else 0
    if not LANGUAGE_WORDS <= len(said) <= LANGUAGE_REQUEST_WORDS or len(said) <= start or said[start] not in REQUEST_VERBS | CONNECTED:
        return None
    if said[start] in CONNECTED:  # "Go back to German, please", not "Back then I learned it in German"
        k = start + 1
        while k < len(said) and said[k] in CONNECTORS | POLITE | PARTICLES:
            k += 1
        if k == start + 1 or k >= len(said) or said[k] not in ALL_NAMES:
            return None
    return language_asked(text)
# Once the utterance ended, the bot goes on after this long, whatever Whisper says by then; a
# question still drops the rest of the answer when its transcript comes.
JUDGE_SECONDS = 1.0
# The echo guard: while the bot plays, what comes in below its own voice coming back is not
# the person. The level of that echo is learnt per person while a part of an answer plays and
# the person is quiet (ECHO_ABOVE_DB over the median or ECHO_PEAK_DB over the loudest tenth,
# whichever is higher, from at least ECHO_LEARN frames, the last ECHO_SAMPLES kept); until then
# CALL_ECHO_DB below what the bot sends (0: no guard). In
# the first SETTLE_SECONDS of each part (the browser's echo cancellation adapting anew) the
# line is SETTLE_DB higher, and at least SETTLE_CAP_DB below what the bot sends.
ECHO_DB = setting("CALL_ECHO_DB", 15)
ECHO_ABOVE_DB = 12.0
ECHO_PEAK_DB = 6.0
ECHO_RANGE_DB = (6.0, 40.0)  # the learnt line, in dB below what the bot sends
ECHO_LEARN = 67  # frames of 30 ms: 2 s of the bot playing
ECHO_SAMPLES = 100
SETTLE_DB = 10.0
SETTLE_CAP_DB = 5.0
SETTLE_SECONDS = 0.3
# How long after the bot's sound its echo can still come back (network, speaker, microphone).
ECHO_SECONDS = 0.6
# The bot's own words heard back within this many seconds are no question: what was heard is
# (nearly: ECHO_SHARE) all one stretch, of two or more words in a row, of a part it played.
ECHO_WORDS_SECONDS = 30
ECHO_SHARE = 0.8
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
# Subtitle credits and farewells it writes, when they are the whole of a transcript (a question
# that names them, with "?", is one): a credit word and a broadcaster with an optional year
# ("Untertitelung des ZDF, 2020", "Copyright WDR 2021", "SWR 2020"), the community credits,
# a bare credit word ("Untertitel", "Copyright 2021"), or a farewell to viewers.
BROADCASTERS = r"(?:zdf(?:neo)?|wdr|swr|ard|br|ndr|mdr|hr|rbb|sr|funk|arte|3sat|orf|srf|tvp|polsat|bbc)"
CREDIT = r"(?:mit\s+)?(?:untertitel(?:ung)?|subtitles?|napisy|copyright|©)"
LINKS = r"(?:(?:im\s+auftrag|des|der|von|by|für|fur|und|przez|:)\s*)*"
INVENTIONS = [re.compile(pattern) for pattern in (
    # A credit word and a broadcaster ("Untertitelung des ZDF, 2020", "Copyright WDR 2021"), or
    # a broadcaster and a year ("SWR 2020"); not a broadcaster alone ("ARD und ZDF", "BBC").
    r"^%s\s*%s%s(?:\s+(?:für|fur|und)\s+%s)*(?:\s*\d{4})?$" % (CREDIT, LINKS, BROADCASTERS, BROADCASTERS),
    r"^%s%s(?:\s+(?:für|fur|und)\s+%s)*\s*\d{4}$" % (LINKS, BROADCASTERS, BROADCASTERS),
    r"^%s?\s*(?:der|von|by|przez|aufgrund\s+der|stworzone\s+przez|wykonane\s+przez)?\s*(?:społeczność|the)?\s*amara(?:\s*org)?"
    r"(?:\s+community)?$" % CREDIT,
    r"^(?:untertitel(?:ung)?|subtitles?|napisy|copyright)(?:\s+(?:von|by|przez)(?:\s+\w+){1,4})?(?:\s*\d{4})?$",
    r"^napisy\s+(?:stworzone|wykonane)\s+przez(?:\s+\w+){1,3}$",
    r"^(?:vielen\s+)?dank(?:e)?\s+fürs\s+zuschauen$",
    r"^thanks?(?:\s+you)?\s+(?:so\s+much\s+)?for\s+watching(?:\s+and\s+see\s+you(?:\s+next\s+time)?)?$",
    r"^(?:dziękuję|dzięki)\s+za\s+(?:uwagę|obejrzenie)$",
)]
# What may follow a credit in the same transcript ("… ZDF, 2020. Vielen Dank.").
AFTER_CREDIT = re.compile(r"^(?:vielen\s+)?dank(?:e)?(?:\s+schön)?$|^thanks?(?:\s+you)?$|^dziękuję$|^tschüss?$|^bye(?:\s+bye)?$"
                          r"|^goodbye$|^ciao$|^bis\s+(?:zum\s+nächsten\s+mal|bald)$|^auf\s+wiedersehen$"
                          r"|^see\s+you(?:\s+next\s+time)?$|^do\s+zobaczenia$")
# What Whisper writes for a breath, a laugh or a sigh, when that is all of it: while the bot
# talks no question (else it may be the person's thanks or goodbye).
BREATHS = {"you", "thank you", "thanks", "bye", "danke", "tschüss", "dziękuję", "dzięki"}
# Of these, what it writes for a short noise (a quarter of a second) in any language: nobody
# answers the bot with a bare "you".
NOISE_WORDS = {"you", "thank you"}

# What a listener says while the bot talks, up to BACKCHANNEL_WORDS of these words in any
# order ("Mm-hmm.", "Ja, ja.", "Ah, okay."): no question, the bot goes on.
BACKCHANNELS = {"mhm", "mhmm", "mmhmm", "mm", "mmm", "hmm", "hm", "hmmm", "uh", "huh", "aha", "ah", "oh", "okay", "ok",
                "ja", "jo", "jep", "genau", "achso", "yes", "yeah", "yep", "right", "sure", "tak", "dobrze", "mmh", "stimmt", "okej", "dobra", "jasne"}
# The same in more than one word: each counts as one of them.
BACKCHANNEL_PHRASES = ("ach so", "alles klar", "na ja", "no tak", "i see", "got it")
BACKCHANNEL_WORDS = 4


# Words that may come before a bot's name at the start of an utterance ("Hey Gemini, …"),
# accents left out (folded).
ADDRESS_LEADS = {"hey", "hi", "hello", "hallo", "halo", "hej", "ej", "ok", "okay", "na", "servus", "moin", "czesc"}
# What after a name makes a near match of it ("Jemini, …") an address; or the end.
ADDRESS_MARKS = ",.!?:;"


def folded(text):
    """Lower case without accents ("Ł" as "l"), as a name sounds in any of the languages."""
    text = unicodedata.normalize("NFKD", text.lower().replace("ł", "l"))
    return "".join(c for c in text if not unicodedata.combining(c))


def edits(a, b):
    """The letters to insert, delete or change to make a into b (Levenshtein)."""
    previous = list(range(len(b) + 1))
    for i, letter in enumerate(a, 1):
        current = [i]
        for j, other in enumerate(b, 1):
            current.append(min(previous[j] + 1, current[j - 1] + 1, previous[j - 1] + (letter != other)))
        previous = current
    return previous[-1]


def near(length):
    """How many edits a heard name of this many letters may be off by: none up to 3, one up
    to 5, else two ("Jemini", "Dżemini" for Gemini; "Klaud" for Claude)."""
    return 0 if length <= 3 else 1 if length <= 5 else 2


def addressed(text, bots):
    """(index into bots of the bot the utterance begins with the name of, the question without
    the name), or (None, text). bots: [{"id", "name"}]; a bot answers to its name, its id (a
    further bot's) and, for a name of several words, its first word when no other bot's name
    has it (of three letters or more). The name, up to three words, may follow one of ADDRESS_LEADS ("Hey Claude"); it is compared without
    case and accents, its words run together ("Chat GPT" for "ChatGPT"). The same name
    addresses; a near one (within near() edits) only when ADDRESS_MARKS or the end follow it
    ("Jemini, wie spät ist es?", not "Cloud storage …" for Claude). The closest wins, then the
    longest ("Gemini Pro" over "Gemini"), then the earlier bot. The name is left out of the question when a mark or a lead word sets
    it apart ("Gemini, wie spät ist es?", "Hey Gemini what time is it"), else the bot is asked
    what was said ("Gemini is a constellation?"); the name alone ("Gemini?") as it was said."""
    def joined(name):
        return "".join(words(folded(name)))

    names, firsts = [], []  # (index, the name folded and run together)
    for index, bot in enumerate(bots):
        name = str(bot.get("name") or "")
        names += [(index, joined(name)), (index, joined(str(bot.get("id") or "")))]
        parts = words(folded(name))
        if len(parts) > 1 and len(parts[0]) >= 3:
            firsts.append((index, parts[0]))
    taken = collections.Counter(n for _, n in names + firsts)
    names = [(index, n) for index, n in names if n] + [(index, n) for index, n in firsts if taken[n] == 1]
    found = list(re.finditer(r"[^\W_]+", text))
    start = 1 if len(found) > 1 and folded(found[0].group()) in ADDRESS_LEADS else 0
    best = None  # (edits, minus where the name ends, index, whether it is set apart)
    for index, name in names:
        for n in range(1, min(4, len(found) - start + 1)):
            # The words of a name stand apart by spaces or a hyphen, never by a mark ("Gemini, pro …").
            if n > 1 and text[found[start + n - 2].end():found[start + n - 1].start()].strip(" \t-"):
                break
            heard = "".join(folded(m.group()) for m in found[start:start + n])
            end = found[start + n - 1].end()
            after = text[end:].lstrip()
            off = edits(heard, name)
            if off and (off > near(len(name)) or (after and after[0] not in ADDRESS_MARKS)):
                continue
            key = (off, -end, index, bool(start) or not after or after[0] in ADDRESS_MARKS)
            best = key if best is None or key[:3] < best[:3] else best
    if best is None:
        return None, text
    rest = text[-best[1]:].lstrip(" \t" + ADDRESS_MARKS)
    return best[2], rest if best[3] and rest.strip() else text


def words(text):
    """The words of a text, lower case."""
    return re.findall(r"[^\W_]+", unicodedata.normalize("NFC", text).lower())


def collapsed(found):
    """Words without what Whisper repeats right after itself ("mhm mhm mhm", "danke danke",
    a subtitle credit twice): each run of the same words, said again at once, once."""
    found = list(found)
    changed = True
    while changed:
        changed = False
        for n in range(1, len(found) // 2 + 1):
            i = 0
            while i + 2 * n <= len(found):
                if found[i:i + n] == found[i + n:i + 2 * n]:
                    del found[i + n:i + 2 * n]
                    changed = True
                else:
                    i += 1
    return found


# A sound asked with "?" that is still only a sound ("Hm?"); any other backchannel asked
# ("Alles klar?", "Stimmt?") is a question.
ASKED_SOUNDS = {"hm", "hmm", "hmmm", "huh", "mhm", "mm", "mmh", "uh"}
_PHRASES = re.compile(r"(?<= )(?:%s)(?= )" % "|".join(map(re.escape, BACKCHANNEL_PHRASES)))


def stretch(heard, said):
    """(the longest run of words of heard in a row in said, whether such a run ends said)."""
    longest, at_end = 0, False
    for i in range(len(heard)):
        for j in range(len(said)):
            n = 0
            while i + n < len(heard) and j + n < len(said) and heard[i + n] == said[j + n]:
                n += 1
            if n > longest or (n == longest and n and j + n == len(said)):
                longest, at_end = n, j + n == len(said)
    return longest, at_end


def backchannel(text):
    """Whether a transcript is only a listener's "mhm", "okay", "ja", "tak", "alles klar"."""
    if text.rstrip().endswith("?") and not all(word in ASKED_SOUNDS for word in words(text)):
        return False
    found = collapsed(_PHRASES.sub("mhm", " %s " % " ".join(collapsed(words(text)))).split())
    return 0 < len(found) <= BACKCHANNEL_WORDS and all(word in BACKCHANNELS for word in found)


def breath(text):
    """Whether a transcript is only what Whisper writes for a breath ("Thank you.", "you")."""
    return " ".join(collapsed(words(text))) in BREATHS


def invented(text):
    """Whether a transcript is nothing, or one of Whisper's inventions (INVENTIONS: the whole
    of it, also said twice; never a question with "?")."""
    text = unicodedata.normalize("NFC", text).strip()
    if not re.search(r"\w", text):
        return True
    if asked_question(text):
        return False
    plain = re.sub(r"\s+", " ", re.sub(r"[^\w\s©:]", " ", text.lower())).strip()
    once = " ".join(collapsed(plain.split()))
    if any(pattern.match(t) for pattern in INVENTIONS for t in (plain, once)):
        return True
    pieces = split_sentences(text)
    return len(pieces) > 1 and bool(re.search(r"\w", pieces[0])) and invented(pieces[0]) and all(
        invented(piece) or AFTER_CREDIT.match(" ".join(words(piece))) for piece in pieces[1:])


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


def for_janus(sdp):
    """An SDP with only the DTLS fingerprints Janus takes: aiortc gives SHA-256, SHA-384 and
    SHA-512, and Janus 1.4.6 on (aio-talk of 2026-12-17 on) refuses an SDP with any hash but
    SHA-256 or SHA-1; the signaling server then answers the offer with "processing_failed"."""
    def kept(line):
        line = line.lower()
        return not line.startswith("a=fingerprint:") or line.startswith(("a=fingerprint:sha-256 ", "a=fingerprint:sha-1 "))

    return "".join(line for line in sdp.splitlines(keepends=True) if kept(line))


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
    it was noise (a cough, a door), unless short() says a short one counts (SHORT_SECONDS: a
    "Ja" or "Nein" while the bot is quiet). It is confirmed once confirm_ms of voice came nearly in a
    row (about seven in eight of the frames of the last stretch that long: 14 of 16 for
    400 ms; 0: never), not by voice scattered over seconds (a television, a fan)."""

    START, WINDOW, PREROLL = 4, 8, 10
    END_MS = 800
    MIN_SECONDS = 0.5
    MAX_SECONDS = 30

    def __init__(self, is_speech, confirm_ms=None, short=None):
        self.is_speech = is_speech
        self.short = short  # () -> whether a short utterance (SHORT_SECONDS) counts now
        self.last_voiced = 0.0  # seconds of voice in the last segment that ended
        confirm_ms = BARGE_IN_MS if confirm_ms is None else confirm_ms
        self.confirm = -(-confirm_ms // VAD_FRAME_MS) if confirm_ms > 0 else 0
        self.run = collections.deque(maxlen=self.confirm + max(2, round(self.confirm / 7)) if self.confirm else 1)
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
                    self.run.clear()
                    self.run.extend(self.recent)
                    began = True
                if self.speech is None:
                    continue
            else:
                self.speech += frame
                self.voiced += voiced
                self.run.append(voiced)
                self.silent = 0 if voiced else self.silent + VAD_FRAME_MS
            if self.confirm and not self.confirmed and sum(self.run) >= self.confirm:
                self.confirmed = confirmed = True
            if self.silent >= self.END_MS or len(self.speech) >= self.MAX_SECONDS * VAD_RATE * 2:
                self.last_voiced = self.voiced * VAD_FRAME_MS / 1000
                least = SHORT_SECONDS if self.short is not None and self.short() else self.MIN_SECONDS
                if self.last_voiced >= least:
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
        self.resumed = collections.OrderedDict()  # key: (when it let go, its stamp) (the latest 32)
        self.stamps = {}  # pauser: the answer it holds (None: it waits for the person)
        self.queued = 0  # bytes queued, ever
        self.sent = 0  # bytes handed out, ever
        self.starts = collections.deque()  # (where, text, answer) of the parts (in bytes queued)
        self.played = collections.deque(maxlen=64)  # (time, text) of the parts that began to play
        self.levels = collections.deque(maxlen=int(ECHO_SECONDS * 1000) // 20 + 1)  # (time, level) of what went out
        self.part_started = float("-inf")
        self.parts_started = 0
        self.answer_started = 0.0  # when the answer's first part began to play
        self.pending = False  # parts of the answer still being made
        self.answers = 0  # answers begun, ever: each its number
        self.playing = 0  # the number of the answer whose part began to play last
        self.dropped = set()  # answers whose rest is not said (the person spoke over them)
        self.in_part = False  # what plays now is a part of an answer (not a tone, not silence)
        self.chimes = bytearray()  # a tone that plays even while the speech is paused
        self.gaps = 0
        self.late = 0.0
        self.echoes = 0  # frames the echo guard took for the bot's own voice

    def say(self, pcm, generation=None, text=None, answer=None):
        """Queues the PCM; not when it was made for an earlier generation, nor for an answer
        dropped. Whether it was. PCM of a generation is a part of an answer (the latest
        begun, unless given; its start counts; its text, when given, is kept once it plays,
        for the echo of its words)."""
        with self.lock:
            if generation is not None and generation != self.generation or answer in self.dropped:
                return False
            if generation is not None:
                self.starts.append((self.queued, text, self.answers if answer is None else answer))
            self.pcm += pcm
            self.queued += len(pcm)
            return True

    def clear(self, resume=False):
        with self.lock:
            self.sent += len(self.pcm)
            self.pcm.clear()
            self.starts.clear()
            self.generation += 1
            self.in_part = False
            if resume:
                self.pausers.clear()
                self.stamps.clear()

    def drop(self, answer):
        """The rest of that answer is not said (what is queued of it, and what of it is still
        being made); newer answers queued behind it are. Seconds dropped, or None when none of
        it was left."""
        with self.lock:
            self.dropped.add(answer)
            newer = [where for where, _, number in self.starts if number > answer]
            cut = (newer[0] - self.sent) if newer else len(self.pcm)
            left = any(number == answer for _, _, number in self.starts) or (self.playing == answer and self.in_part and cut > 0)
            if not left and not (self.pending and self.answers == answer):
                return None
            del self.pcm[:cut]
            self.sent += cut
            self.starts = collections.deque(start for start in self.starts if start[2] != answer)
            if not self.pcm:
                self.in_part = False
            return cut / 2 / SAMPLE_RATE

    def chime(self, pcm):
        """A tone played at once, before anything queued and also while paused."""
        with self.lock:
            self.chimes += pcm

    def held(self):
        """Whether anyone pauses it."""
        with self.lock:
            return bool(self.pausers)

    def pause(self, key, stamp=None):
        with self.lock:
            self.pausers.add(key)
            self.stamps[key] = stamp

    def resume(self, key):
        with self.lock:
            if key in self.pausers:
                self.pausers.discard(key)
                self.resumed[key] = (self.clock(), self.stamps.pop(key, None))
                while len(self.resumed) > 32:
                    self.resumed.popitem(last=False)

    def stamp_held(self, within):
        """The answer someone holds now (or let go of no more than within seconds ago) because
        they spoke over it, if it is still the one playing; else None."""
        with self.lock:
            now = self.clock()
            held = [self.stamps.get(key) for key in self.pausers]
            held += [stamp for at, stamp in self.resumed.values() if now - at <= within]
            return self.playing if self.playing in held and self.playing not in self.dropped else None

    def holds(self, key, within):
        """Whether the key pauses it, or let go of it no more than within seconds ago."""
        with self.lock:
            return key in self.pausers or self.clock() - self.resumed.get(key, (float("-inf"), None))[0] <= within

    def speaking(self):
        with self.lock:
            return len(self.pcm) > 0

    def unsaid(self):
        """Seconds of speech still queued."""
        with self.lock:
            return len(self.pcm) / 2 / SAMPLE_RATE

    def begin(self):
        """A new answer: its counters from zero. Its number."""
        with self.lock:
            self.parts_started = 0
            self.answers += 1
            self.gaps = 0
            self.late = 0.0
            self.echoes = 0
            return self.answers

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
            if self.chimes:
                chunk = bytes(self.chimes[:size])
                del self.chimes[:size]
            elif self.pausers:
                chunk = b""
            else:
                chunk = bytes(self.pcm[:size])
                del self.pcm[:size]
                if not chunk and self.pending:
                    self.gaps += 1
                while chunk and self.starts and self.starts[0][0] < self.sent + len(chunk):
                    _, text, self.playing = self.starts.popleft()
                    if text:
                        self.played.append((now, text))
                    self.part_started = now
                    self.in_part = True
                    self.parts_started += 1
                    if self.parts_started == 1:
                        self.answer_started = now
                self.sent += len(chunk)
                if not self.pcm:
                    self.in_part = False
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


# Abbreviations a sentence does not end at ("z. B.", "e.g.", "np."), and initials.
ABBREVIATIONS = re.compile(r"(?:^|\s)(?:[A-Za-zÄÖÜäöüĄĆĘŁŃÓŚŹŻąćęłńóśźż]\.|z\.|z\.\s?b\.|zb\.|bzw\.|usw\.|ca\.|vgl\.|ggf\.|"
                           r"evtl\.|inkl\.|Nr\.|Dr\.|Prof\.|St\.|e\.g\.|i\.e\.|vs\.|Mr\.|Mrs\.|Ms\.|np\.|tzn\.|tj\.|godz\.|ul\.|"
                           r"m\.in\.|d\.h\.|u\.a\.)$", re.I)
# "Am 3. Oktober", "ok. 5 km" (Polish: about): no sentence ends there.
MONTHS = ("januar", "jänner", "februar", "märz", "april", "mai", "juni", "juli", "august", "september", "oktober",
          "november", "dezember")


def split_sentences(text):
    """A text's sentences, not split after an abbreviation."""
    found = []
    for piece in re.split(r"(?<=[.!?…])\s+", text):
        date = found and re.search(r"(?:^|\s)\d{1,2}\.$", found[-1]) and piece.lower().startswith(MONTHS)
        about = found and re.search(r"(?:^|\s)ok\.$", found[-1], re.I) and piece[:1].isdigit()
        if found and (ABBREVIATIONS.search(found[-1]) or date or about):
            found[-1] += " " + piece
        else:
            found.append(piece)
    return [sentence.strip() for sentence in found if sentence.strip()]


def sentences(text):
    """An answer cut into what is spoken in one go: its first sentence alone (heard as soon
    as it is made), the rest in parts of at least 80 characters. Nothing without a word
    ("---", "…": Piper makes no sound of it)."""
    found = [part for part in split_sentences(text) if re.search(r"\w", part)]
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


# Emoji and pictographs (read by their names otherwise), not signs that mean something: ♯ ♭,
# chess pieces, card suits, ♀ ♂.
EMOJI = re.compile("[\U0001F000-\U0001FAFF\u2600-\u263F\u2641\u2643-\u2653\u2670-\u26FF\u2700-\u27BF"
                   "\u2B00-\u2BFF\u231A\u231B\u23E9-\u23FA\uFE0F\u200D\u20E3]")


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
    text = re.sub(r"^\s*([-*_])(?:\s*\1){2,}\s*$", " ", text, flags=re.M)  # rules
    text = re.sub(r"^\s*(?:[-*+•]|\d+[.)])\s+", "", text, flags=re.M)
    text = EMOJI.sub("", text)
    text = re.sub(r"(\*\*|__|\*|_|~~)(\S(?:.*?\S)?)\1", r"\2", text)
    text = re.sub(r"\s+", " ", text)
    # What was taken out leaves no space before a mark.
    return re.sub(r"\s+([.,!?;:…])", r"\1", text).strip()


# --- a call ---

def decibels(ratio):
    import math  # pylint: disable=import-outside-toplevel

    return 20 * math.log10(max(ratio, 1e-6))


class Hearing:  # pylint: disable=too-many-instance-attributes
    """One person's audio in a call (16 kHz PCM): their utterances go to the call's queue, with
    whether the bot was talking when each began.

    Speaking over the bot: a sound while it talks pauses it at once (it holds the rest). A sound
    that ends as noise, or is not confirmed as speech within HOLD_SECONDS, lets it go on. An
    utterance that ends while it holds the bot is judged (Call.judge): the bot goes on within
    JUDGE_SECONDS, and when Whisper finds a question, the rest of the answer is dropped.

    The echo guard: while the bot plays, a frame is speech only above the level its own voice
    comes back at through this person's microphone, learnt while a part of an answer played
    and the person was quiet."""

    def __init__(self, call, session, is_speech):
        self.call = call
        self.session = session
        self.is_speech = is_speech
        self.segmenter = Segmenter(self.voiced, short=self.quiet)
        self.count = 0
        self.key = None
        self.during = False
        self.chosen = None  # what this segment holds: an answer's number, "playing" (the one playing then) or None
        self.previous = None  # (key, stamp) of this person's latest hold
        self.holding = False
        self.noise = (0.0, 0)  # (when the last short sound was logged, how many since)
        self.held = 0.0
        self.stamp = 0  # the answer playing when the hold began: the one it holds (None: none)
        self.fed = 0.0  # when audio last came
        self.echo = collections.deque(maxlen=ECHO_SAMPLES)  # incoming/outgoing level, the person quiet
        self.onset = collections.deque(maxlen=Segmenter.WINDOW)  # the latest, until no speech began in them
        self.last = (0.0, 0.0)  # (dB of the last voiced frame, dB of the guard's line), below the bot

    def learnt(self):
        """(median, loudest tenth) of the echo learnt, in dB below the bot; None before."""
        if len(self.echo) < ECHO_LEARN:
            return None
        import numpy as np  # pylint: disable=import-outside-toplevel

        return -decibels(float(np.median(self.echo))), -decibels(float(np.percentile(self.echo, 90)))

    def line(self, now):
        """The guard's line, in dB below the bot's level: below it is the bot's echo."""
        learnt = self.learnt()
        if learnt is not None:
            low, high = ECHO_RANGE_DB
            db = min(max(min(learnt[0] - ECHO_ABOVE_DB, learnt[1] - ECHO_PEAK_DB), low), high)
        else:
            db = ECHO_DB
        if now - self.call.speech.part_started < SETTLE_SECONDS:
            db = max(db - SETTLE_DB, SETTLE_CAP_DB)
        return db

    def voiced(self, frame):
        """Whether a 30 ms frame is the person's speech: voiced, and not the bot's echo."""
        speech = self.is_speech(frame)
        if ECHO_DB <= 0:
            return speech
        now = self.call.clock()
        sent = self.call.speech.level(now)
        if sent <= 0:
            return speech
        ratio = rms(frame) / sent
        line = self.line(now)
        above = ratio >= 10 ** (-line / 20)
        # Learnt from what comes in while a part plays and the person is quiet: not their
        # speech (above the line), nor the frames a segment then begins with, nor while anyone
        # holds the bot (nothing of it comes back then).
        if self.segmenter.speech is None and self.call.speech.in_part and not self.call.speech.held() and not (speech and above):
            if len(self.onset) == self.onset.maxlen:
                self.echo.append(self.onset[0])
            self.onset.append(ratio)
        if not speech:
            return False
        self.last = (-decibels(ratio), line)
        if not above:
            self.call.speech.echoes += 1
        return above

    def levels(self):
        return "%.0f dB under the bot, the line at %.0f dB" % self.last

    def quiet(self):
        """Whether a short utterance counts now: the bot is quiet, and has been for
        ECHO_SECONDS (no echo of it to come); or this person holds it over the last moments of
        its own question (a "Ja" over its last word)."""
        speech = self.call.speech
        if not (speech.speaking() or speech.pending) and speech.level() <= 0:
            return True
        return (self.holding and not speech.pending and not speech.starts and speech.unsaid() < TAIL_SECONDS
                and bool(speech.played) and speech.played[-1][1].rstrip().endswith("?"))

    def feed(self, pcm):
        call, speech = self.call, self.call.speech
        self.fed = call.clock()
        heard = self.segmenter.feed(pcm)
        talking = speech.speaking() or speech.pending
        if heard.began:
            self.onset.clear()
            self.count += 1
            self.key = "%s#%x#%d" % (self.session, id(self), self.count)
            self.during = talking or speech.level() > 0
            # Speech that begins while this person's previous sound still holds the bot (it is
            # being judged), or just after (ECHO_SECONDS), goes on from it: it holds the answer
            # that sound held (none when the bot waited for them; also across a cut at
            # MAX_SECONDS). Else: whether the person heard the bot as they began; then a question
            # drops that answer, not when it waited for them (held, and silent for ECHO_SECONDS).
            # Else the answer another person's sound over it holds now or just held (a question
            # after their "mhm"). Else whether the person heard the bot as they began.
            previous = self.previous
            if previous is not None and speech.holds(previous[0], ECHO_SECONDS):
                self.chosen = previous[1]
            else:
                other = speech.stamp_held(ECHO_SECONDS)
                if other is not None:
                    self.chosen = other
                else:
                    self.chosen = "playing" if talking and not speech.held() else None
            self.hold(talking)
        if heard.confirmed or (self.segmenter.speech is not None and self.segmenter.confirmed):
            # Also after the hold ran out (it is speech after all), and when the bot begins to
            # talk while the person is speaking.
            self.hold(talking)
        self.expire()
        if heard.noise:
            if self.holding:
                call.log("went on: a short sound from %s (%s)" % (self.session[:6], self.levels()))
                self.release()
            else:
                at, count = self.noise
                if call.clock() - at >= NOISE_LOG_SECONDS:
                    call.log("%d short sound(s) from %s: no question" % (count + 1, self.session[:6]))
                    self.noise = (call.clock(), 0)
                else:
                    self.noise = (at, count + 1)
        for utterance in heard.ended:
            about = {"session": self.session, "during": self.during, "levels": self.levels(),
                     "short": self.segmenter.last_voiced < Segmenter.MIN_SECONDS}
            if self.holding:
                about.update(key=self.key, stamp=self.stamp)
                self.holding = False  # Call.judge lets it go
                call.judge(utterance, call.clock(), about)
            else:
                call.utterances.put_nowait((utterance, call.clock(), about))
            call.cue("heard")

    def hold(self, talking):
        if not self.holding and talking and BARGE_IN_MS > 0:
            self.holding = True
            self.held = self.call.clock()
            # The answer it holds: the one playing when the person began over it; none when the
            # bot began while they spoke (then it only waits for them).
            self.stamp = self.call.speech.playing if self.chosen == "playing" else self.chosen
            self.previous = (self.key, self.stamp)
            self.call.speech.pause(self.key, self.stamp)
            self.watch()

    def watch(self):
        """Checks the hold again in a moment, also when no more audio comes."""
        try:
            asyncio.get_running_loop().call_later(HOLD_SECONDS / 3, self.stalled)
        except RuntimeError:
            pass

    def stalled(self):
        if not self.holding:
            return
        if self.call.clock() - self.fed > HOLD_SECONDS:
            self.call.log("went on: no audio from %s in %.1f s" % (self.session[:6], HOLD_SECONDS))
            self.release()
            return
        self.expire()
        self.watch()

    def expire(self):
        """The hold ends when the sound is not confirmed as speech within HOLD_SECONDS."""
        if self.holding and not self.segmenter.confirmed and self.call.clock() - self.held > HOLD_SECONDS:
            self.call.log("went on: no speech from %s in %.1f s (%s)" % (self.session[:6], HOLD_SECONDS, self.levels()))
            self.release()

    def close(self):
        """The person left: their hold ends, their short sounds not yet logged are."""
        self.release()
        self.flush()

    def flush(self):
        """The short sounds not yet logged (the log has one line in NOISE_LOG_SECONDS)."""
        if self.noise[1]:
            self.call.log("%d short sound(s) from %s: no question" % (self.noise[1], self.session[:6]))
            self.noise = (self.call.clock(), 0)

    def release(self):
        if self.holding:
            self.call.speech.resume(self.key)
            self.holding = False


class Call:  # pylint: disable=too-many-instance-attributes
    """The bot in one call. ask, transcribe and speak are the work outside the call:

        ask(text) -> answer text (raises AskError with a SAYINGS key); with several bots
            ask(text, bot=id): the bot addressed
        transcribe(pcm16k, fallback language, detect=True) -> (text, language)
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
        # The bots an utterance can address by name ({"id", "name"}), the call bot first: it
        # greets and answers what is said to nobody in particular.
        self.bots = [{"id": str(b.get("id") or ""), "name": str(b.get("name") or "")} for b in params.get("bots") or []
                     if isinstance(b, dict) and str(b.get("name") or "").strip()]
        if not self.bots or self.bots[0]["id"] != str(params.get("bot_id") or ""):
            self.bots.insert(0, {"id": str(params.get("bot_id") or ""), "name": self.bot})
        self.ask, self.transcribe, self.speak, self.settings = ask, transcribe, speak, settings
        self.connect = connect
        self.ws = None
        self.session = None
        self.clock = time.monotonic
        self.speech = Speech()
        self.tasks = set()  # the call's own tasks (judging an utterance, reporting an answer)
        self.hearings = {}  # session: its Hearing
        self.leaving = False  # the goodbye is said: nothing after it
        self.closing = threading.Event()  # the call is over: a question still asked is not waited for
        self.recent = collections.deque(maxlen=16)  # (ended, session, words) of the questions asked lately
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
        try:
            name = (" " + self.caller.split()[0]) if self.caller.strip() else ""
            await self.say(saying("hello", self.language, name=name, bot=self.bot), self.language, remember=False)
            await self.stopped.wait()
        finally:  # also when the greeting fails: no task outlives the call
            for task in tasks:
                task.cancel()
            await asyncio.gather(*tasks, return_exceptions=True)

    async def _close(self):
        self.stopped.set()
        self.closing.set()
        self.speech.clear(resume=True)
        for task in list(self.tasks):
            task.cancel()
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
                self.leaving = True  # nothing more is said: no answer after the goodbye
                self.speech.clear(resume=True)
                try:
                    await self.say(saying("bye", self.language), self.language, remember=False, last=True)
                except Exception as e:  # pylint: disable=broad-except  # it leaves all the same
                    self.log("could not say goodbye: %s: %s" % (type(e).__name__, e))
                # Heard, or the line plays nothing any more.
                deadline = time.monotonic() + self.speech.unsaid() + BYE_GRACE
                while self.speech.speaking() and time.monotonic() < deadline:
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
                                                  "payload": {"type": "offer", "sdp": for_janus(self.publisher.localDescription.sdp), "nick": self.bot}}))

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
                                             "payload": {"type": "answer", "sdp": for_janus(pc.localDescription.sdp)}}))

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
        self.hearings[session] = hearing
        convert = resampler(VAD_RATE)
        try:
            while not self.stopped.is_set():
                try:
                    frame = await track.recv()
                except Exception:  # pylint: disable=broad-except  # the track ended
                    return
                hearing.feed(convert(frame))
        finally:
            hearing.close()
            if self.hearings.get(session) is hearing:
                del self.hearings[session]

    def interrupted(self, session, answer, levels=""):
        """The person spoke over that answer: its rest is not said (a newer one still is)."""
        unsaid = self.speech.drop(answer)
        if unsaid is not None:
            self.log("stopped speaking: speech from %s after %.1f s, %.1f s unsaid, parts said %d/%d%s"
                     % (session[:6], max(0.0, self.clock() - self.speech.answer_started), unsaid,
                        self.speech.parts_started, self.parts, " (%s)" % levels if levels else ""))

    def echoed(self, text):
        """Whether a transcript is what the bot played lately, heard back: one stretch of a part
        in a row, of two or more words, that makes (nearly, ECHO_SHARE) all of it. Not its
        greeting. A question ("?") only when the stretch is the end of a question the bot
        asked (a sentence of a part ending in "?"): a statement's echo comes without one."""
        heard = words(text)
        asked = text.rstrip().endswith("?")
        now = self.clock()
        for at, part in self.speech.played:
            if now - at > ECHO_WORDS_SECONDS:
                continue
            pieces = [p for p in split_sentences(part) if p.rstrip().endswith("?")] if asked else [part]
            for piece in pieces:
                longest, at_end = stretch(heard, words(piece))
                if (at_end or not asked) and longest >= 2 and longest >= ECHO_SHARE * len(heard):
                    return True
        return False

    def not_a_question(self, text, about):
        """Why a transcript is no question ('' when it is one): Whisper's invention, or, said
        while the bot talked, a listener's "mhm" (not a "yes" to the bot's own question) or
        the bot's own words heard back."""
        if invented(text):
            return "nothing said"
        asked = bool(self.speech.played) and self.speech.played[-1][1].rstrip().endswith("?")
        if about.get("short") and backchannel(text) and not asked:
            return "a listener's sound"  # a short "mhm" after the answer: not asked anything
        if about.get("short") and " ".join(collapsed(words(text))) in NOISE_WORDS:
            return "a breath"  # what Whisper writes for a short noise, also after an answer
        if not about.get("during"):
            return ""
        if breath(text):
            return "a breath"
        if backchannel(text) and not asked:
            return "a listener's sound"
        return "the bot's own words" if self.echoed(text) else ""

    def judge(self, utterance, ended, about):
        """An utterance that holds the bot paused: written down at once (one pass of Whisper,
        in the call's language). The bot goes on after JUDGE_SECONDS at the latest; a question
        drops the rest of the answer it interrupted (not a newer one) and is answered."""
        task = asyncio.ensure_future(self._judge(utterance, ended, about))
        task.set_name("judge")
        self.tasks.add(task)
        task.add_done_callback(self.tasks.discard)
        asyncio.get_running_loop().call_later(JUDGE_SECONDS, self.speech.resume, about["key"])

    async def _judge(self, utterance, ended, about):
        try:
            try:
                text, language = await asyncio.get_running_loop().run_in_executor(None, self.transcribe, utterance, self.language, False)
            except Exception as e:  # pylint: disable=broad-except  # not lost: answer() writes it down again
                self.log("could not write down what %s said over the bot: %s: %s" % (about["session"][:6], type(e).__name__, e))
                await self.utterances.put((utterance, ended, about))  # judged there: "mhm", echo and all
                return
            why = self.not_a_question(text, about)
            if why:
                self.log("went on: no question from %s, %d characters, %s" % (about["session"][:6], len(text), why))
                return
            # Only the answer it was asked over (a newer one is said; a cleared one is gone).
            if about.get("stamp") is not None:
                self.interrupted(about["session"], about["stamp"], about.get("levels", ""))
            # Written down again with the language found (the bot has gone on meanwhile); this
            # text when that comes back empty.
            await self.utterances.put((utterance, ended, dict(about, judged=True, first=(text, language))))
        finally:
            self.speech.resume(about["key"])

    # Talking.

    async def say(self, text, language, remember=True, last=False):
        """Says the text, sentence by sentence: the first is heard while the rest is made; then
        the next AHEAD + 1 are made side by side while one plays. When the person speaks over
        it, the rest is not said. When the first was heard (seconds since the monotonic
        clock's start), or None. remember: its words count as its own when heard back. Once the
        goodbye is said (leaving), nothing but it (last)."""
        if self.leaving and not last:
            return None
        loop = asyncio.get_running_loop()
        generation = self.speech.generation
        parts = sentences(text)
        if not parts:
            return None
        answer = self.speech.begin()
        self.parts = len(parts)
        first = None
        making = [loop.run_in_executor(None, self.speak, parts[0], language)]
        try:
            for i, part in enumerate(parts):
                try:
                    pcm = await making[i]
                except Exception as e:  # pylint: disable=broad-except  # a part Piper cannot voice: the others are said
                    self.log("could not say part %d/%d: %s: %s" % (i + 1, len(parts), type(e).__name__, e))
                    pcm = b""
                # The first alone, so that it is heard soon; then side by side.
                while len(making) < min(len(parts), i + AHEAD + 2):
                    making.append(loop.run_in_executor(None, self.speak, parts[len(making)], language))
                if not pcm:
                    continue
                if not self.speech.say(pcm, generation, part if remember else None, answer):
                    break
                if first is None:
                    first = self.clock()
                self.speech.pending = i + 1 < len(parts)
        finally:
            self.speech.pending = False
            for work in making:
                work.cancel()
        if first is not None:
            task = asyncio.ensure_future(self.report(generation, answer))
            self.tasks.add(task)
            task.add_done_callback(self.tasks.discard)
        return first

    async def report(self, generation, answer):
        """Once the answer is said: its parts, gaps, the track's lateness and the frames the
        echo guard held back, in the log."""
        def on():
            return self.speech.generation == generation and answer not in self.speech.dropped and not self.stopped.is_set()

        while on() and self.speech.speaking():
            await asyncio.sleep(0.1)
        if on():
            learnt = ["%s %.0f/%.0f dB" % (session[:6], *(min(db, ECHO_RANGE_DB[1]) for db in hearing.learnt()))
                      for session, hearing in self.hearings.items()
                      if hearing.learnt() is not None]
            self.log("said %d/%d parts, gaps %.1f s, late up to %d ms, %d frames taken for its echo%s"
                     % (self.speech.parts_started, self.parts, self.speech.gaps * FRAME_SAMPLES / SAMPLE_RATE,
                        self.speech.late * 1000, self.speech.echoes,
                        "; its echo (median/loudest tenth, dB under it): " + ", ".join(learnt) if learnt else ""))

    def cue(self, name):
        """Plays a tone, unless the bot is speaking (or the tones are off); while it is paused
        by the person, at once."""
        if name not in self.cues or self.leaving:
            return
        if not self.speech.speaking():
            self.speech.say(self.cues[name])
        elif self.speech.held():
            self.speech.chime(self.cues[name])

    async def think(self):
        """Each utterance written down, asked and answered, one after the other; what was said
        meanwhile goes with the next question. While the answer comes: "one moment" from
        THINKING_SECONDS after the person stopped, then a soft tick every PULSE_SECONDS."""
        while True:
            utterance, ended, about = await self.utterances.get()
            work = asyncio.ensure_future(self.answer(utterance, ended, about))
            saying_ = None
            try:
                await self.wait_for(work, ended)
                answer, language, timings = await work
                if answer and not self.leaving:
                    saying_ = asyncio.ensure_future(self.say(answer, language))
                    await self.wait_for(saying_, ended, heard=True)
                    first = await saying_
                    if timings and first is not None:
                        self.log(timings + ", first word after %.1f s" % (first - ended))
            except asyncio.CancelledError:
                work.cancel()  # the call is over: its question is not waited for
                raise
            except Exception as e:  # pylint: disable=broad-except  # the next question is still answered
                work.cancel()
                if saying_ is not None:
                    saying_.cancel()
                self.log("could not answer: %s: %s" % (type(e).__name__, e))
                try:
                    await self.say(saying("failed", self.language), self.language, remember=False)
                except Exception:  # pylint: disable=broad-except
                    pass

    def listening(self):
        """Whether someone is speaking now (confirmed speech, not yet ended)."""
        return any(hearing.segmenter.speech is not None and hearing.segmenter.confirmed for hearing in self.hearings.values())

    async def wait_for(self, work, ended, heard=False):
        """Until the work is done: "one moment" once it takes THINKING_SECONDS since the
        person stopped (not while someone speaks), then the waiting tone every PULSE_SECONDS.
        heard: the work is saying the answer; until its first part plays, the waiting tone."""
        waited = heard  # "one moment" said, or not to be said
        while True:
            timeout = PULSE_SECONDS if waited else max(0.0, ended + THINKING_SECONDS - self.clock())
            done, _ = await asyncio.wait({work}, timeout=timeout)
            if done or (heard and self.speech.in_part):
                return
            if waited:
                self.cue("waiting")
            elif self.listening():
                ended = self.clock() - THINKING_SECONDS + PULSE_SECONDS  # not over someone speaking: after a pulse
            else:
                await self.say(saying("thinking", self.language), self.language)
                waited = True

    async def answer(self, utterance, ended, about=None):
        """(the answer as spoken, its language, the timings for the log) of an utterance and
        of those that came meanwhile; none for what is no question (not_a_question). An
        utterance judged a question already (Call.judge) is written down again, with its
        language found this time. The same words from another session within SAME_SECONDS
        are asked once (a person on two devices). The call's language changes on a question
        of LANGUAGE_WORDS words or more in another, unless it begins with a request for one
        (language_requested: that one), and on a shorter one that asks for one
        (language_asked)."""
        loop = asyncio.get_running_loop()
        items = [(utterance, ended, about or {})]
        while not self.utterances.empty():
            more, more_ended, more_about = self.utterances.get_nowait()
            items.append((more, more_ended, more_about or {}))
        texts, language = [], None  # texts: (the bot it addresses or None, the question, as said)
        failed = 0
        for pcm, at, heard in items:
            try:
                text, found = await loop.run_in_executor(None, self.transcribe, pcm, self.language)
            except Exception as e:  # pylint: disable=broad-except
                self.log("could not write down %.1f s: %s: %s" % (len(pcm) / 2 / VAD_RATE, type(e).__name__, e))
                if "first" not in heard:
                    failed += 1
                    continue
                text, found = "", None  # a question judged already: its first transcript
            if heard.get("judged"):
                if invented(text):
                    text, found = heard.get("first", ("", None))
                    self.log("written down again: nothing, the first pass kept (%d characters)" % len(text))
                    if invented(text):
                        continue
            else:
                why = self.not_a_question(text, heard)
                if why:
                    self.log("no question: %d characters, %s" % (len(text), why))
                    continue
            said = collapsed(words(text))
            if any(session != heard.get("session") and abs(at - then) <= SAME_SECONDS and said == other
                   for then, session, other in self.recent):
                self.log("no question: %d characters, the same as from another session" % len(text))
                continue
            self.recent.append((at, heard.get("session"), said))
            if len(said) < LANGUAGE_WORDS:
                found = language_asked(text, found) or self.language  # too short to tell, unless it asks for one
            else:
                found = language_requested(text) or found  # "Antworte bitte auf Englisch", said in German
            texts.append((*(addressed(text, self.bots) if len(self.bots) > 1 else (None, text)), text))
            language = language or found
        # One bot answers all of it: the first one addressed, else the call bot.
        who = next((index for index, _, _ in texts if index is not None), 0)
        text = " ".join(question if index == who else said for index, question, said in texts).strip()
        written = self.clock()
        if self.leaving:  # the goodbye is said: not asked
            return "", self.language, ""
        if not text:  # nothing to ask; when Whisper failed on all of it, that is said
            return (saying("failed", self.language) if failed else ""), self.language, ""
        language = language if language in LANGUAGES else self.language
        self.language = language
        self.log("heard %d characters (%s)%s" % (len(text), language, " for %s" % self.bots[who]["name"] if len(self.bots) > 1 else ""))
        ask = functools.partial(self.ask, text, stop=self.closing) if getattr(self.ask, "stoppable", False) else functools.partial(self.ask, text)
        if len(self.bots) > 1:
            ask = functools.partial(ask, bot=self.bots[who]["id"])
        try:
            answer = spoken(await loop.run_in_executor(None, ask))
            if not sentences(answer):  # only emoji, "---", "…": nothing to say
                self.log("no answer: nothing in it to say")
                answer = saying("failed", language)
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
        self.threads = threads or int(setting("WHISPER_THREADS", 2, 1))
        self.model = None
        self.lock = threading.Lock()

    def load(self):
        from faster_whisper import WhisperModel  # pylint: disable=import-outside-toplevel

        with self.lock:
            if self.model is None:
                self.model = WhisperModel(self.directory, device="cpu", compute_type="int8", cpu_threads=self.threads)
            return self.model

    def __call__(self, pcm, fallback="en", detect=True):
        """(text, language) of 16 kHz mono 16-bit PCM; without detect in the fallback language
        (one pass: an utterance judged while the bot holds)."""
        import numpy as np  # pylint: disable=import-outside-toplevel

        audio = np.frombuffer(pcm, dtype=np.int16).astype(np.float32) / 32768
        model = self.load()
        with self.lock:  # one at a time: the CPU is the limit anyway
            if not detect:
                segments, _ = model.transcribe(audio, beam_size=1, language=fallback, condition_on_previous_text=False)
                text = " ".join(s.text.strip() for s in segments if s.no_speech_prob < 0.6 or s.avg_logprob > -1.0)
                return text.strip(), fallback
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
    """ask(text, bot=None): the question through AI in Talk's OCS API as the person (scenario
    "call"), to the bot that took the call (bot: '' the main bot, else a further bot's id) or
    the one addressed (bot=), the answer when its ticket is done. Each bot remembers its own
    part of the call (another bot's conversation is this one's, "@" and its id: "@" alone for
    the main bot)."""
    import urllib.error  # pylint: disable=import-outside-toplevel

    call_bot = bot

    def ask(text, stop=None, bot=None):  # pylint: disable=redefined-outer-name
        to = call_bot if bot is None else bot
        remembered = conversation if to == call_bot else "%s@%s" % (conversation, to)
        try:
            ticket = ocs("POST", "/ocs/v2.php/apps/talk_ai/api/v1/ask", {"scenario": "call", "conversation": remembered, "bot": to,
                                                                         "messages": [{"role": "user", "text": text}]}, user=user)
        except urllib.error.HTTPError as e:
            raise AskError("busy" if e.code == 429 else "failed", "ask: HTTP %d" % e.code) from e
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            if stop is not None and stop.is_set():
                raise AskError("failed", "the call ended")
            time.sleep(poll)
            result = ocs("GET", "/ocs/v2.php/apps/talk_ai/api/v1/result/" + urllib.parse.quote(ticket["id"]), user=user)
            if result.get("state") == "done":
                return str(result.get("text") or "")
            if result.get("state") == "error":
                raise AskError("busy" if result.get("error") in ("busy", "rate-limited") else "failed", str(result.get("error")))
        raise AskError("failed", "no answer in time")

    ask.stoppable = True  # it takes stop: an Event that ends its waiting (the call is over)
    return ask


def basic_auth(user, secret):
    """AppAPI's AUTHORIZATION-APP-API value: the person it acts as, and the ExApp's secret."""
    return base64.b64encode(("%s:%s" % (user, secret)).encode()).decode()
