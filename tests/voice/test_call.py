# SPDX-License-Identifier: AGPL-3.0-or-later
"""Tests of voice/exapp/call.py (the bot in a call), run inside its image as test_voice.py.
Without the signaling server: the messages, the cutting of speech into utterances, what is
said and how a question is asked. The call itself, end to end against Talk's
high-performance backend: call_e2e.py (docs/developer.md, "Calls")."""

import asyncio
import hashlib
import hmac
import os
import sys
import time
import unittest
import urllib.error

sys.path.insert(0, os.environ.get("VOICE_APP", "/opt/exapp"))
import call  # noqa: E402  pylint: disable=wrong-import-position


class MessagesTest(unittest.TestCase):
    def test_hello_is_an_internal_client_with_the_hmac_of_the_secret(self):
        message = call.hello("s3cret", "https://cloud.example")
        auth = message["hello"]["auth"]
        self.assertEqual(auth["type"], "internal")
        self.assertEqual(auth["params"]["backend"], "https://cloud.example")
        random = auth["params"]["random"]
        self.assertGreaterEqual(len(random), 32)
        self.assertEqual(auth["params"]["token"], hmac.new(b"s3cret", random.encode(), hashlib.sha256).hexdigest())
        self.assertIn("internal-incall", message["hello"]["features"])

    def test_websocket_address_from_talks_setting(self):
        for server, url in [("https://signal.example/", "wss://signal.example/spreed"),
                            ("https://signal.example/standalone-signaling", "wss://signal.example/standalone-signaling/spreed"),
                            ("wss://signal.example/spreed", "wss://signal.example/spreed"),
                            ("http://talk:8081", "ws://talk:8081/spreed")]:
            self.assertEqual(call.websocket_url(server), url)

    def test_people_are_not_internal_nor_virtual_sessions(self):
        users = [{"sessionId": "me", "inCall": 3, "internal": True},
                 {"sessionId": "anna", "inCall": 7},
                 {"sessionId": "recorder", "inCall": 1, "internal": True},
                 {"sessionId": "phone", "inCall": 3, "virtual": True},
                 {"sessionId": "ben", "inCall": 0}]
        self.assertEqual(call.people(users, "me"), {"anna": 7, "ben": 0})
        self.assertEqual(call.people(users, "me", internal=True), {"anna": 7, "recorder": 1, "ben": 0})

    def test_ice_servers_from_talks_settings(self):
        servers = call.ice_servers({"stunservers": [{"urls": ["signal.example:3478"]}],
                                    "turnservers": [{"urls": ["turn:signal.example:3478?transport=udp", "other:x"],
                                                     "username": "u", "credential": "c"}]})
        self.assertEqual(servers[0].urls, ["stun:signal.example:3478"])
        self.assertEqual((servers[1].urls, servers[1].username, servers[1].credential),
                         (["turn:signal.example:3478?transport=udp"], "u", "c"))


class SegmenterTest(unittest.TestCase):
    FRAME = b"\x00" * call.VAD_FRAME_BYTES

    def feed(self, pattern, confirm_ms=400):
        """Frames by a pattern of 1 (speech) and 0 (silence); the utterances' lengths in frames,
        and the rest of what was heard."""
        voiced = iter(pattern)
        segmenter = call.Segmenter(lambda frame: next(voiced) == "1", confirm_ms)
        heard = segmenter.feed(self.FRAME * len(pattern))
        return [len(u) // call.VAD_FRAME_BYTES for u in heard.ended], heard

    def test_speech_then_silence_is_one_utterance_with_what_came_before(self):
        silence_to_end = -(-call.Segmenter.END_MS // call.VAD_FRAME_MS)
        lengths, heard = self.feed("0" * 20 + "1" * 30 + "0" * silence_to_end)
        self.assertTrue(heard.began)
        self.assertTrue(heard.confirmed)
        self.assertEqual(lengths, [call.Segmenter.PREROLL + 30 - call.Segmenter.START + silence_to_end])

    def test_a_click_is_no_utterance(self):
        lengths, heard = self.feed("0" * 10 + "1" * 3 + "0" * 60)
        self.assertEqual((lengths, heard.began, heard.confirmed, heard.noise), ([], False, False, False))

    def test_a_short_sound_begins_but_is_not_confirmed_and_ends_as_noise(self):
        for frames in (4, 5, 10, 13):  # 120 to 390 ms
            lengths, heard = self.feed("1" * frames + "0" * 40)
            self.assertEqual((lengths, heard.began, heard.confirmed, heard.noise), ([], True, False, True), frames)

    def test_420_ms_of_speech_is_confirmed(self):
        for frames in (14, 20):
            _, heard = self.feed("1" * frames)
            self.assertTrue(heard.began and heard.confirmed, frames)
        _, heard = self.feed("1" * 13)
        self.assertFalse(heard.confirmed)

    def test_scattered_voice_is_not_confirmed(self):
        # A television or a fan: voice in half or three quarters of the frames, for seconds.
        for pattern in ("10" * 200, "1101" * 100):
            _, heard = self.feed(pattern)
            self.assertTrue(heard.began, pattern[:4])
            self.assertFalse(heard.confirmed, pattern[:4])

    def test_no_barge_in_is_never_confirmed(self):
        _, heard = self.feed("1" * 60, confirm_ms=0)
        self.assertTrue(heard.began)
        self.assertFalse(heard.confirmed)

    def test_a_long_speech_is_cut(self):
        frames = call.Segmenter.MAX_SECONDS * 1000 // call.VAD_FRAME_MS + 50
        lengths, _ = self.feed("1" * frames)
        self.assertEqual(len(lengths), 1)


class SpeechTest(unittest.TestCase):
    def test_frames_are_speech_then_silence(self):
        speech = call.Speech()
        speech.say(b"\x01\x00" * 1000)
        self.assertTrue(speech.speaking())
        self.assertEqual(speech.frame(), b"\x01\x00" * 960)
        self.assertEqual(speech.frame(), b"\x01\x00" * 40 + b"\x00\x00" * 920)
        self.assertFalse(speech.speaking())
        speech.say(b"\x01\x00" * 10)
        speech.clear()
        self.assertEqual(speech.frame(), b"\x00\x00" * 960)

    def test_a_pause_keeps_the_rest_and_resume_says_it(self):
        speech = call.Speech()
        speech.say(b"\x01\x00" * 960, 0)
        speech.say(b"\x02\x00" * 960, 0)
        self.assertEqual(speech.frame(), b"\x01\x00" * 960)
        speech.pause("anna#1")
        self.assertEqual(speech.frame(), b"\x00\x00" * 960)
        self.assertEqual(speech.frame(), b"\x00\x00" * 960)
        self.assertTrue(speech.speaking())
        speech.resume("anna#1")
        self.assertEqual(speech.frame(), b"\x02\x00" * 960)
        self.assertEqual(speech.parts_started, 2)
        self.assertEqual(speech.gaps, 0)

    def test_two_pauses_hold_until_both_end(self):
        speech = call.Speech()
        speech.say(b"\x01\x00" * 960)
        speech.pause("anna#1")
        speech.pause("ben#1")
        speech.resume("anna#1")
        self.assertEqual(speech.frame(), b"\x00\x00" * 960)
        speech.resume("ben#1")
        self.assertEqual(speech.frame(), b"\x01\x00" * 960)

    def test_silence_while_parts_are_made_is_a_gap(self):
        speech = call.Speech()
        speech.pending = True
        speech.frame()
        speech.frame()
        speech.pending = False
        speech.frame()
        self.assertEqual(speech.gaps, 2)

    def test_what_was_made_before_a_clear_is_not_said(self):
        speech = call.Speech()
        generation = speech.generation
        self.assertTrue(speech.say(b"\x01\x00", generation))
        speech.clear()
        self.assertFalse(speech.say(b"\x02\x00", generation))
        self.assertFalse(speech.speaking())
        self.assertTrue(speech.say(b"\x03\x00"))

    def test_tones_are_short_quiet_and_without_clicks(self):
        tones = call.cues()
        for name, pcm in tones.items():
            samples = [int.from_bytes(pcm[i:i + 2], "little", signed=True) for i in range(0, len(pcm), 2)]
            self.assertLess(len(samples), call.SAMPLE_RATE * 0.2, name)
            self.assertLess(max(abs(x) for x in samples), 32767 * 0.15, name)
            self.assertLess(abs(samples[0]) + abs(samples[-1]), 100, name)

        def peak(pcm):
            return max(abs(int.from_bytes(pcm[i:i + 2], "little", signed=True)) for i in range(0, len(pcm), 2))

        self.assertLess(peak(tones["waiting"]), peak(tones["heard"]))

    def test_an_answer_is_said_first_sentence_alone_the_rest_in_parts(self):
        text = "Ja. Berlin ist die Hauptstadt. Sie hat 3,7 Millionen Einwohner! Und viele Seen? Mehr weiß ich nicht."
        parts = call.sentences(text)
        self.assertEqual(parts[0], "Ja.")
        self.assertEqual(" ".join(parts), text)
        self.assertTrue(all(len(part) >= 80 for part in parts[1:-1]))
        self.assertEqual(call.sentences("  "), [])
        self.assertEqual(call.sentences("Ohne Punkt"), ["Ohne Punkt"])

    def test_resampled_to_48k(self):
        self.assertEqual(len(call.to_48k(b"\x00\x00" * 22050, 22050)), 48000 * 2)
        self.assertEqual(call.to_48k(b"ab", 48000), b"ab")

    def test_spoken_without_markdown_links_and_citations(self):
        self.assertEqual(call.spoken("## Berlin\n\n**Berlin** is the capital [1]. See [the page](https://x.example) or https://y.example.\n"
                                     "- one\n- two\n```\ncode\n```"),
                         "Berlin Berlin is the capital. See the page or one two")

    def test_whispers_inventions_are_no_question(self):
        for text in ["", " . ", "Untertitel im Auftrag des ZDF, 2020", "Thank you for watching!", "Napisy stworzone przez społeczność"]:
            self.assertTrue(call.invented(text), text)
        for text in ["Wie spät ist es?", "Subtitles are on in this film, can you turn them off and tell me how? " * 2]:
            self.assertFalse(call.invented(text), text)

    def test_sayings_in_the_language_or_english(self):
        self.assertEqual(call.saying("hello", "de", name=" Anna", bot="Claude"), "Hallo Anna, hier ist Claude. Was kann ich für dich tun?")
        self.assertEqual(call.saying("thinking", "fr"), "One moment.")


class AskTest(unittest.TestCase):
    def test_the_question_goes_as_the_person_and_the_answer_comes_back(self):
        requests = []
        states = iter([{"state": "running"}, {"state": "done", "text": "Berlin."}])

        def ocs(method, path, body=None, user=""):
            requests.append((method, path, body, user))
            return {"id": "t1"} if method == "POST" else next(states)

        ask = call.asker(ocs, "anna", "call-abc-1", poll=0, bot="gemini")
        self.assertEqual(ask("Was ist die Hauptstadt?"), "Berlin.")
        self.assertEqual(requests[0], ("POST", "/ocs/v2.php/apps/talk_ai/api/v1/ask",
                                       {"scenario": "call", "conversation": "call-abc-1", "bot": "gemini",
                                        "messages": [{"role": "user", "text": "Was ist die Hauptstadt?"}]}, "anna"))
        self.assertEqual(requests[1][1], "/ocs/v2.php/apps/talk_ai/api/v1/result/t1")

    def test_busy_and_failures_are_said(self):
        def busy(method, path, body=None, user=""):
            raise urllib.error.HTTPError(path, 429, "Too Many Requests", {}, None)

        with self.assertRaises(call.AskError) as caught:
            call.asker(busy, "anna", "c", poll=0)("x")
        self.assertEqual(caught.exception.key, "busy")

        def failing(method, path, body=None, user=""):
            return {"id": "t"} if method == "POST" else {"state": "error", "error": "no-key"}

        with self.assertRaises(call.AskError) as caught:
            call.asker(failing, "anna", "c", poll=0)("x")
        self.assertEqual(caught.exception.key, "failed")


class Recorder(call.Speech):
    """Speech that keeps what was said in order, and is never still speaking (so a tone is
    always played)."""

    def __init__(self):
        super().__init__()
        self.said = []

    def say(self, pcm, generation=None, text=None):
        if generation is not None and generation != self.generation:
            return False
        self.said.append(pcm)
        return True

    def speaking(self):
        return False


class ThinkingTest(unittest.TestCase):
    """What the bot says between a question and its answer, with Whisper, the AI and Piper
    replaced: each spoken text comes out as its bytes."""

    def setUp(self):
        self.saved = call.THINKING_SECONDS, call.PULSE_SECONDS
        call.THINKING_SECONDS, call.PULSE_SECONDS = 0.1, 0.1

    def tearDown(self):
        call.THINKING_SECONDS, call.PULSE_SECONDS = self.saved

    def run_question(self, ask, speak=None):
        """What was said for one question, as texts and tone names."""
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                        ask, lambda pcm, language, detect=True: ("What is the capital?", "en"),
                        speak or (lambda text, language: text.encode()), lambda: {})
        bot.speech = Recorder()
        bot.log = lambda message: None
        names = {pcm: name for name, pcm in bot.cues.items()}

        async def question():
            await bot.utterances.put((b"\x00\x00" * 16000, time.monotonic(), {}))
            thinking = asyncio.ensure_future(bot.think())
            while bot.utterances.qsize() or not any(b"Berlin" in pcm for pcm in bot.speech.said):
                await asyncio.sleep(0.02)
            await asyncio.sleep(0.05)
            thinking.cancel()

        asyncio.run(asyncio.wait_for(question(), 5))
        return [names.get(pcm) or pcm.decode() for pcm in bot.speech.said]

    def test_a_quick_answer_comes_alone(self):
        self.assertEqual(self.run_question(lambda text: "Berlin."), ["Berlin."])

    def test_a_slow_answer_gets_one_moment_and_then_ticks(self):
        def slow(text):
            time.sleep(0.45)
            return "Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire."

        said = self.run_question(slow)
        self.assertEqual(said[0], "One moment.")
        self.assertGreaterEqual(said.count("waiting"), 2)
        self.assertEqual(set(said[1:-2]), {"waiting"})
        self.assertEqual(said[-2:], ["Berlin.", "It has been the capital since 1990, and before that of Prussia and the German Empire."])

    def test_speaking_over_the_answer_stops_the_rest(self):
        class Interrupted(Recorder):
            def say(self, pcm, generation=None, text=None):
                said = super().say(pcm, generation, text)
                if said and pcm == b"Berlin.":
                    self.clear()  # the person's question was judged while the first sentence played
                return said

        def ask(text):
            return "Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire."

        original = Recorder
        globals()["Recorder"] = Interrupted
        try:
            self.assertEqual(self.run_question(ask), ["Berlin."])
        finally:
            globals()["Recorder"] = original

    def test_the_first_part_alone_then_the_next_side_by_side(self):
        made = {}

        def speak(text, language):
            begun = time.monotonic()
            time.sleep(0.3)
            made[text] = (begun, time.monotonic())
            return text.encode()

        answer = ("Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire. "
                  "It has about 3.7 million people today, more than any other city of the whole country. "
                  "Its best known sight is the Brandenburg Gate, at the end of the avenue Unter den Linden.")
        parts = call.sentences(answer)
        self.assertEqual(len(parts), 4)
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                        None, None, speak, lambda: {})
        bot.speech = Recorder()
        bot.log = lambda message: None
        asyncio.run(bot.say(answer, "en"))
        self.assertEqual([pcm.decode() for pcm in bot.speech.said], parts, "all of it, in order")
        (first, first_done), (second, second_done), (third, _) = (made[part] for part in parts[:3])
        self.assertGreaterEqual(second, first_done, "the first is made alone")
        self.assertLess(third, second_done, "the second and third are made side by side")


class NoQuestionTest(unittest.TestCase):
    """What a person says while the bot talks that is no question, and what is one."""

    def setUp(self):
        self.bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                             None, None, None, lambda: {})

    def played(self, *parts):
        for part in parts:
            self.bot.speech.played.append((self.bot.clock(), part))

    def why(self, text, during=True):
        return self.bot.not_a_question(text, {"during": during})

    def test_a_listeners_sound_is_none_but_a_yes_to_its_question_is(self):
        self.played("It has been the capital since 1990, and before that of Prussia.")
        for text in ["Mhm.", "Okay!", "Ja", "tak", "Uh huh.", "Mm-hmm.", "Mm hmm", "Ja, ja.", "Okay, okay.", "Yeah, yeah.",
                     "Tak, tak.", "Ah, okay.", "Hmm.", "Achso.", "Genau, genau."]:
            self.assertEqual(self.why(text), "a listener's sound", text)
        for text in ["Thank you.", "you", "Bye.", "Danke.", "Dziękuję."]:
            self.assertEqual(self.why(text), "nothing said", text)
        for text in ["Okay, and what about Bonn?", "Ja, aber warum?", "No.", "Thank you, and the weather?"]:
            self.assertEqual(self.why(text), "", text)
        self.assertEqual(self.why("Mhm.", during=False), "")
        self.played("Shall I tell you more about it?")
        self.assertEqual(self.why("Yes."), "")
        self.assertEqual(self.why(" . "), "nothing said")

    def test_its_own_words_heard_back_are_none(self):
        self.played("Berlin is the capital of Germany since 1990, and before that of Prussia.")
        for text in ["the capital of Germany since", "of Germany", "Germany since 1990.", "and before that of Prussia"]:
            self.assertEqual(self.why(text), "the bot's own words", text)
        self.assertEqual(self.why("Germany 1990 Prussia Berlin capital before"), "", "its words, not in its order")

    def test_questions_with_its_words_are_questions(self):
        self.played("Berlin is the capital of Germany since 1990, and before that of Prussia.")
        for text in ["Why is Berlin the capital?", "And what is the capital of France?", "Why is Berlin the capital of Germany?"]:
            self.assertEqual(self.why(text), "", text)
        self.played("Die Hauptstadt von Deutschland ist Berlin, seit 1990 wieder für das ganze Land.")
        for text in ["Ist das die Hauptstadt?", "Seit wann ist die Hauptstadt von Deutschland Berlin?"]:
            self.assertEqual(self.why(text), "", text)

    def test_the_greeting_is_not_its_own_words(self):
        async def greet():
            self.bot.speak = lambda text, language: text.encode()
            await self.bot.say(call.saying("hello", "en", name=" Anna", bot="Claude"), "en", remember=False)
            while self.bot.speech.speaking():
                self.bot.speech.frame()

        asyncio.run(greet())
        self.assertEqual(len(self.bot.speech.played), 0)
        self.assertEqual(self.why("Hello Claude, this is Anna"), "")
        self.assertEqual(self.why("What can you do for me?"), "")

    def test_only_what_was_played_counts(self):
        self.bot.speech.say(b"\x01\x00" * 960, 0, "It has been the capital since 1990, and before that of Prussia.")
        self.assertEqual(self.why("it has been the capital since 1990"), "", "queued, never played")
        self.bot.speech.frame()
        self.assertFalse(self.bot.speech.in_part, "said to its end")
        self.assertEqual(self.why("it has been the capital since 1990"), "the bot's own words")

    def test_a_report_ends_when_the_call_ends_mid_answer(self):
        async def run():
            self.bot.speak = lambda text, language: text.encode() * 100
            self.bot.log = lambda message: None
            await self.bot.say("Berlin. It has been the capital since 1990, and before that of Prussia.", "en")
            self.assertTrue(self.bot.tasks, "the report waits for the answer to be said")
            self.bot.stopped.set()  # the person hung up: nothing plays the rest any more
            await asyncio.sleep(0.25)
            return list(self.bot.tasks)

        self.assertEqual(asyncio.run(run()), [])


class Played:
    """The bot in a call on a clock of its own: each tick plays 20 ms of its Speech and hears
    20 ms from the person (Hearing, with a VAD by level), so a whole answer takes no time.
    Whisper writes down what the test says (heard)."""

    def __init__(self, heard="What about Bonn?"):
        self.now = 1000.0
        self.bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                             None, self.transcribe, None, lambda: {})
        self.heard = heard
        self.whisper_seconds = 0.0
        self.bot.clock = lambda: self.now
        self.bot.speech = call.Speech(clock=lambda: self.now)
        self.bot.cues = {}
        self.log = []
        self.bot.log = self.log.append
        self.hearing = call.Hearing(self.bot, "anna5678", lambda frame: call.rms(frame) > 200)
        self.played = []

    def transcribe(self, pcm, language, detect=True):
        time.sleep(self.whisper_seconds)
        return (self.heard.pop(0) if isinstance(self.heard, list) else self.heard), language

    def judging(self):
        return [task for task in self.bot.tasks if task.get_name() == "judge"]

    async def tick(self, heard=None, wait=True):
        """20 ms: what the bot plays, and what the person's microphone gives (16 kHz PCM).
        wait: until Whisper's verdict on what ended (a quick fake Whisper)."""
        self.played.append(self.bot.speech.frame())
        self.now += 0.02
        self.hearing.feed(heard if heard is not None else b"\x00\x00" * 320)
        await asyncio.sleep(0)
        if wait and self.judging():
            await asyncio.wait(self.judging())

    def lines(self, start):
        return [line for line in self.log if line.startswith(start)]


def voice_like(seconds, seed, envelope=True):
    """48 kHz PCM that sounds like speech to a VAD by level: noise in syllables of 200 ms."""
    import numpy as np  # pylint: disable=import-outside-toplevel

    count = int(seconds * call.SAMPLE_RATE)
    noise = np.random.default_rng(seed).normal(0, 1, count)
    syllables = 0.55 + 0.45 * np.sin(np.arange(count) / call.SAMPLE_RATE * 2 * np.pi * 5) if envelope else 0.64
    return (noise * syllables * 5000).clip(-32767, 32767).astype(np.int16).tobytes()


def to_16k(pcm48, gain=1.0):
    import numpy as np  # pylint: disable=import-outside-toplevel

    samples = np.frombuffer(pcm48, dtype=np.int16)[::3].astype(np.float32) * gain
    return samples.clip(-32767, 32767).astype(np.int16).tobytes()


def mixed(*pcms):
    import numpy as np  # pylint: disable=import-outside-toplevel

    total = sum(np.frombuffer(pcm, dtype=np.int16).astype(np.float32) for pcm in pcms)
    return total.clip(-32767, 32767).astype(np.int16).tobytes()


SILENT_16K = b"\x00\x00" * 320


class BargeInTest(unittest.TestCase):
    """Speaking over the bot: a sound pauses it, a question stops it, anything else lets it
    go on; its own voice coming back is not the person."""

    PARTS = 4

    def answer(self, played):
        generation = played.bot.speech.generation
        played.bot.parts = self.PARTS
        played.bot.speech.begin()
        for i in range(self.PARTS):
            played.bot.speech.say(voice_like(1.0, i), generation, "Part %d of the answer." % i)
        return generation

    def play(self, played, person=lambda i: None, echo_gain=0.0, ticks=600):
        """Ticks until the answer is said (and some more): the person's sound by tick, and
        the bot's own echo at that gain 200 ms later."""
        async def run():
            for i in range(ticks):
                echo = played.played[-10] if echo_gain and len(played.played) >= 10 else None
                sound = person(i)
                parts = [to_16k(echo, echo_gain)] if echo else []
                parts += [sound] if sound is not None else []
                await played.tick(mixed(*parts) if parts else SILENT_16K)
                if i > 300 and not played.bot.speech.speaking() and not played.bot.tasks:
                    break

        asyncio.run(run())

    def assert_whole(self, played, generation):
        self.assertEqual(played.bot.speech.generation, generation, played.log)
        self.assertEqual(played.bot.speech.parts_started, self.PARTS)
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), self.PARTS * 50)
        self.assertTrue(played.bot.utterances.empty(), "no question")

    def burst(self, seconds, gain=2.0, seed=9):
        return [to_16k(voice_like(0.02, seed + i), gain) for i in range(int(seconds / 0.02))]

    def test_a_150_ms_sound_leaves_the_answer_whole(self):
        played = Played()
        generation = self.answer(played)
        sound = self.burst(0.16)
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 58 else None)
        self.assert_whole(played, generation)
        self.assertTrue(played.lines("went on: a short sound"), played.log)

    def test_a_judged_mhm_lets_it_go_on(self):
        played = Played(heard="Mm-hmm.")
        generation = self.answer(played)
        sound = self.burst(0.7)  # long enough to be written down
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 85 else None)
        self.assert_whole(played, generation)
        self.assertTrue(played.lines("went on: no question"), played.log)

    def test_a_long_mhm_with_a_slow_whisper_pauses_it_only_a_second(self):
        played = Played(heard="Mhm.")
        played.whisper_seconds = 3.0
        generation = self.answer(played)
        sound = self.burst(0.6)

        async def run():
            i = 0
            while not played.judging():  # until the mhm ended (600 ms, then 800 ms of silence)
                await played.tick(sound[i - 50] if 50 <= i < 80 else None, wait=False)
                i += 1
            ended = time.monotonic()
            while played.played[-1] == b"\x00\x00" * 960:
                await played.tick(wait=False)
                await asyncio.sleep(0.01)
            resumed = time.monotonic() - ended
            while played.judging() or played.bot.speech.speaking():
                await played.tick(wait=False)
                await asyncio.sleep(0.002)
            return resumed

        resumed = asyncio.run(run())
        self.assertLess(resumed, 1.2)
        self.assert_whole(played, generation)

    def test_a_450_ms_okay_leaves_the_answer_whole(self):
        played = Played(heard="Okaaay.")
        generation = self.answer(played)
        sound = self.burst(0.46, gain=2.0)
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 73 else None)
        self.assert_whole(played, generation)
        self.assertFalse(played.lines("stopped speaking"), played.log)

    def test_two_coughs_600_ms_apart_leave_the_answer_whole(self):
        played = Played(heard="")
        generation = self.answer(played)
        sound = self.burst(0.2)
        self.play(played, lambda i: sound[(i - 50) % 40] if 50 <= i < 60 or 90 <= i < 100 else None)
        self.assert_whole(played, generation)
        self.assertFalse(played.lines("stopped speaking"), played.log)

    def test_a_television_pauses_it_no_longer_than_the_hold(self):
        played = Played()
        generation = self.answer(played)
        loud = to_16k(voice_like(0.02, 3, envelope=False), 2.0)
        # Voice in every other 30 ms frame, from 1 s on, for longer than the answer.
        self.play(played, lambda i: loud if i >= 50 and i % 3 == 0 else None, ticks=500)
        self.assertEqual(played.bot.speech.generation, generation, played.log)
        self.assertEqual(played.bot.speech.parts_started, self.PARTS)
        self.assertEqual(len(played.lines("went on: no speech")), 1, played.log)
        self.assertGreaterEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), self.PARTS * 50)

    def test_a_question_over_it_stops_the_rest_and_says_so(self):
        played = Played()
        generation = self.answer(played)
        sound = self.burst(1.0)
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 100 else None)
        self.assertNotEqual(played.bot.speech.generation, generation)
        self.assertFalse(played.bot.speech.speaking())
        self.assertEqual(played.bot.utterances.qsize(), 1)
        _, _, about = played.bot.utterances.get_nowait()
        self.assertEqual(about["text"], "What about Bonn?", "written down once")
        stopped = played.lines("stopped speaking")
        self.assertEqual(len(stopped), 1, played.log)
        self.assertIn("speech from anna56", stopped[0])
        self.assertIn("parts said 2/4", stopped[0])
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played[58:]), 0, "silent from the first sound on")

    def echoed(self):
        """The bot's answer with its own voice coming back at -20 dB, 200 ms late; Whisper
        writes down a question (what an echo heard as speech would become)."""
        played = Played(heard="What about Bonn?")
        generation = self.answer(played)
        self.play(played, echo_gain=0.1)
        return played, generation

    def test_its_own_echo_is_not_the_person(self):
        played, generation = self.echoed()
        self.assert_whole(played, generation)
        self.assertGreater(played.bot.speech.echoes, 0)
        self.assertEqual(played.lines("went on"), [], "never paused")

    def test_without_the_guard_the_echo_pauses_it_again_and_again(self):
        saved = call.ECHO_DB
        call.ECHO_DB = 0
        try:
            played, generation = self.echoed()
        finally:
            call.ECHO_DB = saved
        self.assertGreaterEqual(len(played.lines("went on")), 3, played.log)

    def test_hello_over_the_greeting_does_not_teach_the_guard_their_voice(self):
        played = Played(heard="What about Bonn?")
        generation = played.bot.speech.generation
        played.bot.speech.say(voice_like(3.0, 40), generation)  # the greeting: no words kept
        hallo = self.burst(0.3, gain=1.0, seed=50)
        self.play(played, lambda i: hallo[i % 15] if 15 <= i < 30 or 60 <= i < 75 else None, echo_gain=0.03, ticks=200)
        generation = self.answer(played)
        sound = self.burst(1.0, gain=0.316, seed=20)
        self.play(played, lambda i: sound[i - 75] if 75 <= i < 125 else None, echo_gain=0.03)
        self.assertNotEqual(played.bot.speech.generation, generation, played.log)
        self.assertTrue(played.lines("stopped speaking"), played.log)

    def test_two_questions_over_an_answer_are_both_answered(self):
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                        lambda text: "Answer to %s" % text, lambda pcm, language, detect=True: (pcm.decode(), language),
                        lambda text, language: b"\x01\x00" * 960 * 5, lambda: {})
        bot.log = lambda message: None
        bot.cues = {}
        saved = call.JUDGE_SECONDS
        call.JUDGE_SECONDS = 0.2

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            generation = bot.speech.generation
            bot.speech.begin()
            bot.speech.say(b"\x01\x00" * 960 * 50, generation, "The first answer, long.")
            for key in ("anna#1", "anna#2"):  # the second began before the first was judged
                bot.speech.pause(key)
            about = {"session": "anna", "during": True, "generation": generation}
            bot.judge(b"What is the capital of Germany?", bot.clock(), dict(about, key="anna#1"))
            await asyncio.sleep(0.3)  # its answer is being said, still held by the second
            bot.judge(b"And of France?", bot.clock(), dict(about, key="anna#2"))
            for _ in range(400):
                bot.speech.frame()
                await asyncio.sleep(0.005)
            thinking.cancel()
            return [text for _, text in bot.speech.played]

        try:
            played = asyncio.run(run())
        finally:
            call.JUDGE_SECONDS = saved
        self.assertIn("Answer to What is the capital of Germany?", played)
        self.assertIn("Answer to And of France?", played)

    def test_a_person_10_db_below_the_bot_still_stops_it(self):
        for echo_gain in (0.0, 0.03):  # good echo cancellation, or its echo 30 dB down
            played = Played()
            generation = self.answer(played)
            sound = self.burst(1.0, gain=0.316, seed=20)
            self.play(played, lambda i: sound[i - 75] if 75 <= i < 125 else None, echo_gain=echo_gain)
            self.assertNotEqual(played.bot.speech.generation, generation, (echo_gain, played.log))
            self.assertEqual(len(played.lines("stopped speaking")), 1, played.log)

    def test_the_echo_level_is_learnt_so_a_quiet_person_is_heard(self):
        def quiet_question(played):
            sound = self.burst(1.0, gain=0.18, seed=30)  # about 15 dB below the bot, after 2.5 s of it
            self.play(played, lambda i: sound[i - 125] if 125 <= i < 175 else None)

        played = Played()
        generation = self.answer(played)
        quiet_question(played)
        self.assertNotEqual(played.bot.speech.generation, generation, "with no echo coming back, a quiet person is heard")
        saved = call.ECHO_LEARN
        call.ECHO_LEARN = 10 ** 6  # never learnt: the fixed line, CALL_ECHO_DB
        try:
            played = Played()
            generation = self.answer(played)
            quiet_question(played)
            self.assertEqual(played.bot.speech.generation, generation, "the fixed line alone would not hear them")
        finally:
            call.ECHO_LEARN = saved


class CallsTest(unittest.TestCase):
    def test_join_checks_and_one_call_per_conversation(self):
        made = []

        class Idle:
            def __init__(self, token):
                self.token = token
                self.stopped = asyncio.Event()

            async def run(self):
                await asyncio.sleep(3600)

            def stop(self, why):
                pass

        def factory(token, params):
            made.append(token)
            return Idle(token)

        calls = call.Calls(factory)
        params = {"secret": "s", "backend": "https://cloud.example"}
        self.assertEqual(calls.join({"token": "../x"} | params), "bad-request")
        self.assertEqual(calls.join({"token": "abcd1234"}), "bad-request")
        self.assertEqual(calls.join({"token": "abcd1234"} | params), "")
        self.assertEqual(calls.join({"token": "abcd1234"} | params), "")
        self.assertEqual(made, ["abcd1234"])
        for token in ["efgh5678", "ijkl9012"][: call.MAX_ACTIVE - 1]:
            self.assertEqual(calls.join({"token": token} | params), "")
        self.assertEqual(calls.join({"token": "mnop3456"} | params), "busy")


if __name__ == "__main__":
    unittest.main()
