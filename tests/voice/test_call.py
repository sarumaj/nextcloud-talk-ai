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

    def say(self, pcm, generation=None):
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
                        ask, lambda pcm, language: ("What is the capital?", "en"),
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
            def say(self, pcm, generation=None):
                said = super().say(pcm, generation)
                if said and pcm == b"Berlin.":
                    self.clear()  # the person speaks while the first sentence plays
                return said

        def ask(text):
            return "Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire."

        original = Recorder
        globals()["Recorder"] = Interrupted
        try:
            self.assertEqual(self.run_question(ask), ["Berlin."])
        finally:
            globals()["Recorder"] = original

    def test_the_next_part_is_made_while_one_is_said(self):
        started = []

        def speak(text, language):
            started.append(text)
            time.sleep(0.1)
            return text.encode()

        def ask(text):
            return "Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire."

        began = time.monotonic()
        self.assertEqual(self.run_question(ask, speak)[-1], ask("")[8:])
        self.assertLess(time.monotonic() - began, 0.35, "the two parts were made side by side")

    def test_a_listeners_sound_or_the_bots_own_words_are_no_question(self):
        transcripts = iter(["Mhm.", "It has been the capital since 1990 and before that", "What about Bonn?"])
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                        lambda text: "Bonn.", lambda pcm, language: (next(transcripts), "en"), lambda text, language: text.encode(), lambda: {})
        bot.log = lambda message: None
        bot.said.append((bot.clock(), "It has been the capital since 1990, and before that of Prussia."))
        during = {"session": "anna", "during": True, "key": None}

        async def run():
            return [await bot.answer(b"", time.monotonic(), during) for _ in range(2)] + [await bot.answer(b"", time.monotonic(), {})]

        answers = asyncio.run(run())
        self.assertEqual([a[0] for a in answers], ["", "", "Bonn."])


class Played:
    """The bot in a call on a clock of its own: each tick plays 20 ms of its Speech and hears
    20 ms from the person (Hearing, with a VAD by level), so a whole answer takes no time."""

    def __init__(self, test):
        self.now = 1000.0
        self.bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en"},
                             None, None, None, lambda: {})
        self.bot.clock = lambda: self.now
        self.bot.speech = call.Speech(clock=lambda: self.now)
        self.bot.cues = {}
        self.log = []
        self.bot.log = self.log.append
        self.hearing = call.Hearing(self.bot, "anna5678", lambda frame: call.rms(frame) > 200)
        self.played = []

    def tick(self, heard=None):
        """20 ms: what the bot plays, and what the person's microphone gives (16 kHz PCM)."""
        self.played.append(self.bot.speech.frame())
        self.now += 0.02
        self.hearing.feed(heard if heard is not None else b"\x00\x00" * 320)


def voice_like(seconds, seed):
    """48 kHz PCM that sounds like speech to a VAD by level: noise in syllables of 200 ms."""
    import numpy as np  # pylint: disable=import-outside-toplevel

    count = int(seconds * call.SAMPLE_RATE)
    noise = np.random.default_rng(seed).normal(0, 1, count)
    syllables = 0.55 + 0.45 * np.sin(np.arange(count) / call.SAMPLE_RATE * 2 * np.pi * 5)
    return (noise * syllables * 5000).clip(-32767, 32767).astype(np.int16).tobytes()


def to_16k(pcm48, gain=1.0):
    import numpy as np  # pylint: disable=import-outside-toplevel

    samples = np.frombuffer(pcm48, dtype=np.int16)[::3].astype(np.float32) * gain
    return samples.clip(-32767, 32767).astype(np.int16).tobytes()


class BargeInTest(unittest.TestCase):
    """Speaking over the bot: a short sound pauses it and it goes on; speech stops it; its own
    voice coming back is neither."""

    PARTS = 4

    def answer(self, played):
        generation = played.bot.speech.generation
        played.bot.parts = self.PARTS
        for i in range(self.PARTS):
            played.bot.speech.say(voice_like(1.0, i), generation)
        return generation

    def test_a_150_ms_sound_leaves_the_answer_whole(self):
        played = Played(self)
        generation = self.answer(played)
        burst = to_16k(voice_like(0.02, 9), 2.0)
        for i in range(400):
            played.tick(burst if 50 <= i < 58 else None)  # 160 ms at 1 s
            if not played.bot.speech.speaking():
                break
        self.assertEqual(played.bot.speech.generation, generation)
        self.assertEqual(played.bot.speech.parts_started, self.PARTS)
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), self.PARTS * 50)
        self.assertTrue(played.bot.utterances.empty())
        self.assertTrue(any(line.startswith("went on: a short sound") for line in played.log), played.log)

    def test_speech_over_it_stops_the_rest_and_says_so(self):
        played = Played(self)
        generation = self.answer(played)
        burst = to_16k(voice_like(0.02, 9), 2.0)
        for i in range(400):
            played.tick(burst if 50 <= i < 100 else None)  # one second of speech at 1 s
        self.assertNotEqual(played.bot.speech.generation, generation)
        self.assertFalse(played.bot.speech.speaking())
        self.assertEqual(played.bot.utterances.qsize(), 1)
        stopped = [line for line in played.log if line.startswith("stopped speaking")]
        self.assertEqual(len(stopped), 1, played.log)
        self.assertIn("speech from anna56 after 1.4 s", stopped[0])
        self.assertIn("parts said 2/4", stopped[0])

    def test_its_own_echo_is_not_the_person(self):
        played = Played(self)
        generation = self.answer(played)
        delay = 10  # 200 ms of 20 ms frames
        for _ in range(400):
            echo = played.played[-delay] if len(played.played) >= delay else b"\x00\x00" * 960
            played.tick(to_16k(echo, 0.1))  # -20 dB
            if not played.bot.speech.speaking() and len(played.played) > self.PARTS * 50 + delay + 60:
                break
        self.assertEqual(played.bot.speech.generation, generation)
        self.assertEqual(played.bot.speech.parts_started, self.PARTS)
        self.assertTrue(played.bot.utterances.empty(), "no question")

    def test_without_the_guard_the_echo_would_stop_it(self):
        saved = call.ECHO_DB
        call.ECHO_DB = 0
        try:
            self.test_its_own_echo_is_not_the_person()
        except AssertionError:
            return
        finally:
            call.ECHO_DB = saved
        self.fail("the test's echo is loud enough to matter")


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
