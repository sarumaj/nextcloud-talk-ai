# SPDX-License-Identifier: AGPL-3.0-or-later
"""Tests of voice/exapp/call.py (the bot in a call), run inside its image as test_voice.py.
Without the signaling server: the messages, the cutting of speech into utterances, what is
said and how a question is asked. The call itself, end to end against Talk's
high-performance backend: call_e2e.py (docs/developer.md, "Calls")."""

import asyncio
import hashlib
import importlib.util
import hmac
import json
import os
import sys
import threading
import time
import unicodedata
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

    def test_the_sdp_keeps_only_the_fingerprints_janus_takes(self):
        sdp = ("v=0\r\na=fingerprint:sha-256 AA:BB\r\na=fingerprint:sha-384 CC:DD\r\nm=audio 9 UDP/TLS/RTP/SAVPF 96\r\n"
               "a=fingerprint:SHA-512 EE:FF\r\na=fingerprint:sha-1 11:22\r\na=setup:actpass\r\n")
        self.assertEqual(call.for_janus(sdp), "v=0\r\na=fingerprint:sha-256 AA:BB\r\nm=audio 9 UDP/TLS/RTP/SAVPF 96\r\n"
                                              "a=fingerprint:sha-1 11:22\r\na=setup:actpass\r\n")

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

    def test_parts_without_a_word_are_not_said(self):
        self.assertEqual(call.sentences(call.spoken("Klar. ---")), ["Klar."])
        self.assertEqual(call.sentences(call.spoken("...")), [])
        self.assertEqual(call.sentences(call.spoken("Siehe oben. —")), ["Siehe oben."])
        self.assertEqual(call.sentences(call.spoken("Gut.\n\n***")), ["Gut."])
        self.assertEqual(call.sentences(call.spoken("Gut.\n\n___")), ["Gut."])
        self.assertEqual(call.spoken("Super 😊 gemacht! 👍"), "Super gemacht!")
        self.assertEqual(call.spoken("C♯ und ♭, ♔ ♀ ♂ ⏰ ⌚ 1️⃣ €"), "C♯ und ♭, ♔ ♀ ♂ 1 €")
        self.assertEqual(call.spoken("I ♥ Berlin, ♠ ♦ ♣."), "I ♥ Berlin, ♠ ♦ ♣.")

    def test_no_sentence_ends_at_an_abbreviation(self):
        self.assertEqual(call.split_sentences("Meinst du z. B. Berlin oder Bonn? Ja. E.g. this one. Np. tak. Das ist ok. Gut."),
                         ["Meinst du z. B. Berlin oder Bonn?", "Ja.", "E.g. this one.", "Np. tak.", "Das ist ok.", "Gut."])
        self.assertEqual(call.split_sentences("Wir haben z.B. Äpfel. Am 3. Oktober ist Feiertag. To jest ok. 5 km stąd. Tu m.in. psy. "
                                              "Pan Ł. Nowak. Am 3. Tag."),
                         ["Wir haben z.B. Äpfel.", "Am 3. Oktober ist Feiertag.", "To jest ok. 5 km stąd.", "Tu m.in. psy.",
                          "Pan Ł. Nowak.", "Am 3.", "Tag."])

    def test_words_are_compared_composed(self):
        self.assertEqual(call.words("Gru\u0308n, gro\u00dfe"), ["grün", "große"])

    def test_whispers_inventions_are_no_question(self):
        for text in ["", " . ", "Untertitel im Auftrag des ZDF, 2020", "Thank you for watching!", "Napisy stworzone przez społeczność"]:
            self.assertTrue(call.invented(text), text)
        for text in ["Wie spät ist es?", "Subtitles are on in this film, can you turn them off and tell me how? " * 2,
                     "Napisy do filmu, gdzie je znajdę?", "Kannst du die Untertitel einschalten?", "Copyright: who owns my photo?",
                     "Untertitel von Netflix, wie schalte ich die ein?", "Copyright von Bildern im Internet?",
                     "Wer macht die Untertitel im Auftrag des ZDF?", "Was heißt amara.org?", "Napisy przez kogo?", "Untertitel?",
                     "Das ZDF bringt heute was?", "Gib mir die Untertitel von Netflix", "Subtitles by Netflix are on, how do I switch them off",
                     "BBC", "Funk", "ARD und ZDF", "Und der WDR", "Von der ARD", "Untertitel?!", "Untertitel?…", "Vielen Dank.",
                     "Untertitel im Auftrag des ZDF, 2020. Und was kommt heute?",
                     "Untertitel im Auftrag des ZDF, 2020. Erzähl mir was über Bonn.", "... Danke.", "… Danke schön.", ". Thank you.",
                     "... Vielen Dank.", "Napisy stworzone przez mojego brata i siostrę w zeszłym roku", "Tschüs.", "Ciao!", "Goodbye.",
                     "See you next time.", "Bis bald.", "Do zobaczenia.", "Danke. Tschüss!", "Thank you. Bye."]:
            self.assertFalse(call.invented(text), text)
        for text in ["Mit Untertitel im Auftrag des ZDF, 2020.", "Untertitelung des ZDF, 2020", "Untertitel des ZDF, 2020",
                     "Copyright WDR 2021", "Untertitel: ZDF 2020", "© BR 2018", "SWR 2020", "Untertitel im Auftrag des ZDF für funk, 2017",
                     "Untertitel", "Copyright 2021", "Napisy stworzone przez społeczność Amara.org", "Napisy stworzone przez społeczność",
                     "Subtitles by the Amara.org community", "Untertitel von Stephanie Geiges", "Danke fürs Zuschauen!",
                     "Vielen Dank fürs Zuschauen.", "Dzięki za obejrzenie!", "Thank you for watching!",
                     "SWR 2020. SWR 2020.", unicodedata.normalize("NFD", "Dzięki za obejrzenie!"),
                     "Untertitelung aufgrund der Amara.org-Community", "Untertitel der Amara.org-Community",
                     "Untertitel im Auftrag des ZDF, 2020. Vielen Dank.", "Napisy wykonane przez Jan Kowalski",
                     "Napisy stworzone przez Jana", "Thank you for watching and see you next time.",
                     "SWR 2020 SWR 2020", "Untertitel im Auftrag des ZDF für funk 2017 Untertitel im Auftrag des ZDF für funk 2017",
                     "Untertitel im Auftrag des ZDF, 2020. Danke schön.", "Napisy stworzone przez społeczność Amara.org. Dziękuję.",
                     "Untertitel im Auftrag des ZDF, 2020. Tschüss.", "Untertitel im Auftrag des ZDF, 2020. Bis zum nächsten Mal.",
                     "Thank you for watching. Bye.", "Napisy stworzone przez społeczność Amara.org. Do zobaczenia.",
                     "Untertitel im Auftrag des ZDF, 2020. Tschüs.", "Untertitel im Auftrag des ZDF, 2020. Ciao.",
                     "Thank you for watching. Goodbye.", "Thank you for watching. See you next time.",
                     "Untertitel im Auftrag des ZDF, 2020. Auf Wiedersehen.", "Untertitel im Auftrag des ZDF, 2020. Bis bald."]:
            self.assertTrue(call.invented(text), text)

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

    def test_each_addressed_bot_remembers_its_own_part(self):
        bodies = []

        def ocs(method, path, body=None, user=""):
            bodies.append(body)
            return {"id": "t"} if method == "POST" else {"state": "done", "text": "ok"}

        ask = call.asker(ocs, "anna", "call-abc-1", poll=0)
        ask("a")
        ask("b", bot="gemini")
        ask("c", bot="")
        self.assertEqual([(b["bot"], b["conversation"]) for b in bodies if b],
                         [("", "call-abc-1"), ("gemini", "call-abc-1@gemini"), ("", "call-abc-1")])
        ask = call.asker(ocs, "anna", "call-abc-2", poll=0, bot="main")
        ask("d", bot="")
        self.assertEqual(bodies[-2]["conversation"], "call-abc-2@", "the main bot's apart from a bot with the id main")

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


class AddressTest(unittest.TestCase):
    """Which bot an utterance is for, in a call with several: its name at the start."""

    BOTS = [{"id": "", "name": "Claude"}, {"id": "gemini", "name": "Gemini"}]

    def test_the_name_at_the_start_picks_the_bot_and_leaves_the_question(self):
        for text, expected in [
            ("Gemini, wie spät ist es?", (1, "wie spät ist es?")),
            ("Hey Gemini what time is it", (1, "what time is it")),
            ("CLAUDE! Was ist los?", (0, "Was ist los?")),
            ("Gémini: quelle heure est-il ?", (1, "quelle heure est-il ?")),
            ("Wie spät ist es?", (None, "Wie spät ist es?")),
            ("Was meint Gemini dazu?", (None, "Was meint Gemini dazu?")),
        ]:
            self.assertEqual(call.addressed(text, self.BOTS), expected, text)

    def test_a_misheard_name_counts_only_when_set_apart(self):
        self.assertEqual(call.addressed("Jemini, wie spät?", self.BOTS), (1, "wie spät?"))
        self.assertEqual(call.addressed("Dżemini, która godzina?", self.BOTS), (1, "która godzina?"))
        self.assertEqual(call.addressed("Klaud, hilf mir.", self.BOTS), (0, "hilf mir."))
        self.assertEqual(call.addressed("Cloud storage is cheap?", self.BOTS), (None, "Cloud storage is cheap?"))
        self.assertEqual(call.addressed("Max, hi", [{"id": "", "name": "Mia"}]), (None, "Max, hi"), "short names exactly")

    def test_a_name_not_set_apart_or_alone_is_asked_as_said(self):
        self.assertEqual(call.addressed("Gemini is a constellation?", self.BOTS), (1, "Gemini is a constellation?"))
        self.assertEqual(call.addressed("Gemini?", self.BOTS), (1, "Gemini?"))
        self.assertEqual(call.addressed("Gemini, -5 plus 2?", self.BOTS), (1, "-5 plus 2?"))

    def test_ids_first_words_and_names_run_together(self):
        bots = [{"id": "", "name": "Claude Main"}, {"id": "gpt", "name": "ChatGPT"}]
        self.assertEqual(call.addressed("Claude Main, hallo", bots), (0, "hallo"))
        self.assertEqual(call.addressed("Claude, hallo", bots), (0, "hallo"))
        self.assertEqual(call.addressed("Chat GPT, hallo", bots), (1, "hallo"))
        self.assertEqual(call.addressed("GPT, hallo", bots), (1, "hallo"))
        shared = [{"id": "", "name": "Gemini"}, {"id": "pro", "name": "Gemini Pro"}]
        self.assertEqual(call.addressed("Gemini, hallo", shared), (0, "hallo"), "a first word two bots share is the one of that name")
        self.assertEqual(call.addressed("Gemini Pro, hallo", shared), (1, "hallo"))
        self.assertEqual(call.addressed("Gemini, pro or con?", shared), (0, "pro or con?"), "not across a comma")


class AddressedCallTest(unittest.TestCase):
    """A call with two bots: who is asked, one answer after the other."""

    def call_with(self, heard, ask):
        texts = iter(heard)
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "language": "en", "bot": "Claude",
                                     "bot_id": "", "bots": [{"id": "", "name": "Claude"}, {"id": "gemini", "name": "Gemini"},
                                                            "junk", {"id": "x", "name": " "}]},
                        ask, lambda pcm, language, detect=True: (next(texts), "en"), lambda text, language: text.encode(), lambda: {})
        bot.speech = Recorder()
        bot.log = lambda message: None
        return bot

    def test_the_addressed_bot_answers_else_the_call_bot(self):
        asked = []

        def ask(text, bot=None):
            asked.append((bot, text))
            return "Berlin."

        bot = self.call_with(["Gemini, what is the capital of Germany?", "And of Poland?"], ask)
        self.assertEqual([b["id"] for b in bot.bots], ["", "gemini"])
        asyncio.run(bot.answer(b"\x00\x00" * 16000, time.monotonic()))
        asyncio.run(bot.answer(b"\x00\x00" * 16000, time.monotonic()))
        self.assertEqual(asked, [("gemini", "what is the capital of Germany?"), ("", "And of Poland?")])

    def test_with_one_bot_the_question_is_what_was_said(self):
        asked = []
        bot = call.Call("abcdef12", {"secret": "s", "backend": "https://cloud.example", "bot": "Claude", "bot_id": ""},
                        lambda text: asked.append(text) or "Fog.", lambda pcm, language, detect=True: ("Cloud, fog or mist?", "en"),
                        lambda text, language: text.encode(), lambda: {})
        bot.speech, bot.log = Recorder(), lambda message: None
        asyncio.run(bot.answer(b"\x00\x00" * 16000, time.monotonic()))
        self.assertEqual(asked, ["Cloud, fog or mist?"])

    def test_utterances_together_go_to_the_first_bot_named(self):
        asked = []
        bot = self.call_with(["What is the capital of Germany?", "Gemini, and of Poland?", "Claude, and France?"],
                             lambda text, bot=None: asked.append((bot, text)) or "Berlin.")

        async def answer():
            for _ in range(2):
                await bot.utterances.put((b"\x00\x00" * 16000, time.monotonic(), {}))
            return await bot.answer(b"\x00\x00" * 16000, time.monotonic())

        asyncio.run(answer())
        self.assertEqual(asked, [("gemini", "What is the capital of Germany? and of Poland? Claude, and France?")])

    def test_one_answer_at_a_time(self):
        running, most, said = [0], [0], []
        lock = threading.Lock()

        def ask(text, bot=None):
            with lock:
                running[0] += 1
                most[0] = max(most[0], running[0])
            time.sleep(0.05)
            with lock:
                running[0] -= 1
            return "%s: Berlin." % (bot or "claude")

        bot = self.call_with(["Gemini, the capital?", "Claude, the capital?"], ask)

        async def two():
            thinking = asyncio.ensure_future(bot.think())
            await bot.utterances.put((b"\x00\x00" * 16000, time.monotonic(), {}))
            while not bot.speech.said:
                await asyncio.sleep(0.01)
            await bot.utterances.put((b"\x00\x00" * 16000, time.monotonic(), {}))
            while len([p for p in bot.speech.said if b"Berlin" in p]) < 2:
                await asyncio.sleep(0.01)
            thinking.cancel()
            said.extend(p.decode() for p in bot.speech.said if b"Berlin" in p)

        asyncio.run(asyncio.wait_for(two(), 5))
        self.assertEqual(said, ["gemini: Berlin.", "claude: Berlin."])
        self.assertEqual(most[0], 1)


class Recorder(call.Speech):
    """Speech that keeps what was said in order, and is never still speaking (so a tone is
    always played)."""

    def __init__(self):
        super().__init__()
        self.said = []

    def say(self, pcm, generation=None, text=None, answer=None):
        if generation is not None and generation != self.generation or answer in self.dropped:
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

    def test_ticks_go_on_until_the_answer_is_heard(self):
        def slow_voice(text, language):
            time.sleep(0.35)  # Piper making a long first sentence
            return text.encode()

        said = self.run_question(lambda text: "Berlin.", slow_voice)
        self.assertEqual(said[-1], "Berlin.")
        self.assertGreaterEqual(said[:-1].count("waiting"), 2, said)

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
            def say(self, pcm, generation=None, text=None, answer=None):
                said = super().say(pcm, generation, text, answer)
                if said and pcm == b"Berlin.":
                    self.drop(answer)  # the person's question was judged while the first sentence played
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

    def test_its_own_question_with_an_abbreviation_heard_back(self):
        self.played("Meinst du z. B. Berlin oder Bonn?")
        self.assertEqual(self.why("Meinst du z. B. Berlin oder Bonn?"), "the bot's own words")

    def test_a_short_you_is_a_noise(self):
        self.played("Berlin is the capital.")
        for text in ["you", "Thank you."]:
            self.assertEqual(self.bot.not_a_question(text, {"short": True}), "a breath", text)
        self.assertEqual(self.bot.not_a_question("Danke.", {"short": True}), "", "a real word")
        self.assertEqual(self.bot.not_a_question("Thank you.", {}), "", "long enough to be meant")

    def test_what_whisper_repeats_counts_once(self):
        self.played("It has been the capital since 1990, and before that of Prussia.")
        for text in ["Mhm. Mhm. Mhm. Mhm. Mhm.", "ja ja ja ja ja", "Ach so, ach so, ach so, ach so."]:
            self.assertEqual(self.why(text), "a listener's sound", text)
        self.assertEqual(self.why("Danke. Danke. Danke. Danke. Danke."), "a breath")
        self.assertEqual(self.why("Untertitel im Auftrag des ZDF für funk, 2017. Untertitel im Auftrag des ZDF für funk, 2017."),
                         "nothing said")
        self.assertEqual(self.why("Ja, ja, aber warum?"), "")

    def test_a_short_mhm_after_an_answer_is_none_but_a_short_yes_to_its_question_is(self):
        self.played("Berlin is the capital.")
        self.assertEqual(self.bot.not_a_question("Mhm.", {"short": True}), "a listener's sound")
        self.assertEqual(self.bot.not_a_question("Danke.", {"short": True}), "")
        self.played("Shall I tell you more about it?")
        self.assertEqual(self.bot.not_a_question("Ja.", {"short": True}), "")

    def test_a_listeners_sound_is_none_but_a_yes_to_its_question_is(self):
        self.played("It has been the capital since 1990, and before that of Prussia.")
        for text in ["Mhm.", "Okay!", "Ja", "tak", "Uh huh.", "Mm-hmm.", "Mm hmm", "Ja, ja.", "Okay, okay.", "Yeah, yeah.",
                     "Tak, tak.", "Ah, okay.", "Hmm.", "Achso.", "Genau, genau.", "Ach so.", "Alles klar.", "Stimmt.", "Na ja.",
                     "Okej, okej.", "No tak.", "Dobra.", "Jasne.", "I see.", "Got it.", "Mmh.", "Ach so, ach so.",
                     "Alles klar, alles klar.", "I see, I see.", "No tak, no tak.", "Na ja, na ja.", "Got it, got it.",
                     "Ach so, alles klar.", "Hm?", "Huh?", "Mhm?"]:
            self.assertEqual(self.why(text), "a listener's sound", text)
        for text in ["Thank you.", "you", "Bye.", "Danke.", "Dziękuję."]:
            self.assertEqual(self.why(text), "a breath", text)
            self.assertEqual(self.why(text, during=False), "", "said after an answer: the person's own " + text)
        for text in ["Okay, and what about Bonn?", "Ja, aber warum?", "No.", "Nein.", "Thank you, and the weather?", "Okay, stop.",
                     "I see nothing.", "Got it wrong?", "Alles klar?", "Stimmt?", "Jasne?", "Okay?"]:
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
        self.assertEqual(self.why("Germany."), "", "one word is not enough to tell")

    def test_its_own_question_heard_back_is_its_own_words(self):
        for part, text in [("Berlin has about 3.7 million people. Do you want to know more about its history? I can also tell you "
                            "about Bonn, the old capital.", "know more about its history?"),
                           ("Do you want it, do you want it?", "do you want it?"),("Berlin is big. Shall I tell you more about it?", "tell you more about it?"),
                           ("Möchtest du mehr über Berlin wissen?", "mehr über Berlin wissen?"),
                           ("Soll ich dir noch mehr erzählen?", "noch mehr erzählen?")]:
            self.played(part)
            self.assertEqual(self.why(text), "the bot's own words", text)
        self.played("Berlin is the capital of Germany since 1990.", "Es kostet hundert Euro im Monat.")
        for text in ["Since 1990?", "Hundert Euro?", "Shall I tell you more?"]:
            self.assertEqual(self.why(text), "", text)

    def test_questions_with_its_words_are_questions(self):
        self.played("Berlin is the capital of Germany since 1990, and before that of Prussia.")
        for text in ["Why is Berlin the capital?", "And what is the capital of France?", "Why is Berlin the capital of Germany?"]:
            self.assertEqual(self.why(text), "", text)
        self.played("Die Hauptstadt von Deutschland ist Berlin, seit 1990 wieder für das ganze Land.")
        for text in ["Ist das die Hauptstadt?", "Seit wann ist die Hauptstadt von Deutschland Berlin?"]:
            self.assertEqual(self.why(text), "", text)
        for part, text in [("The meeting is on Monday at ten.", "Is the meeting on Monday?"),
                           ("Der Zug fährt um zehn Uhr ab.", "Fährt der Zug um zehn?"),
                           ("Berlin is the capital of Germany since 1990.", "Since 1990?"),
                           ("Es kostet hundert Euro im Monat.", "Hundert Euro?"),
                           ("The meeting is on Monday at ten.", "the meeting on Monday"),  # without "?": a reordering
                           ("Der Zug fährt um zehn Uhr ab.", "Fährt der Zug um zehn")]:
            self.played(part)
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
        self.assertEqual(played.bot.speech.dropped, set(), played.log)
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

    def test_a_confirmed_450_ms_sound_that_ends_as_noise_leaves_the_answer_whole(self):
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
        self.assertEqual(played.bot.speech.dropped, set())
        self.assertEqual(played.bot.speech.parts_started, self.PARTS)
        self.assertEqual(len(played.lines("went on: no speech")), 1, played.log)
        self.assertGreaterEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), self.PARTS * 50)

    def test_a_question_over_it_stops_the_rest_and_says_so(self):
        played = Played()
        generation = self.answer(played)
        sound = self.burst(1.0)
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 100 else None)
        self.assertTrue(played.bot.speech.dropped)
        self.assertFalse(played.bot.speech.speaking())
        self.assertEqual(played.bot.utterances.qsize(), 1)
        _, _, about = played.bot.utterances.get_nowait()
        self.assertTrue(about["judged"], "judged a question: written down again with its language found")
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

    def test_the_guard_learns_its_echo_not_the_persons_voice(self):
        played = Played(heard="What about Bonn?")
        hearing, speech = played.hearing, played.bot.speech
        speech.say(voice_like(1.5, 40), speech.generation)  # the greeting: no words kept
        loud = self.burst(0.3, gain=1.0, seed=50)
        soft = self.burst(0.06, gain=0.24, seed=60)  # how a "Hallo" begins, under the line
        click = self.burst(0.02, gain=2.0, seed=70)[0]  # single loud frames: no speech begins
        hallo = soft + loud

        def person(i):
            if 10 <= i < 10 + len(hallo):
                return hallo[i - 10]
            return click if i >= 70 and i % 20 == 0 else None

        async def greet():
            i = 0
            while speech.speaking() or i < 10:
                echo = to_16k(played.played[-10], 0.03) if len(played.played) >= 10 else SILENT_16K
                sound = person(i)
                await played.tick(mixed(echo, sound) if sound is not None else echo)
                i += 1
            learnt = len(hearing.echo)
            for _ in range(30):  # the 0.6 s after it: no part plays
                await played.tick(to_16k(played.played[-10], 0.03))
            return learnt

        learnt = asyncio.run(greet())
        self.assertGreater(learnt, 0)
        self.assertEqual(len(hearing.echo), learnt, "nothing learnt once no part plays")
        self.assertLess(max(hearing.echo), 0.1, "none of the person's frames learnt (-20 dB at most: the echo is at -30)")
        generation = self.answer(played)
        sound = self.burst(1.0, gain=0.316, seed=20)
        self.play(played, lambda i: sound[i - 150] if 150 <= i < 200 else None, echo_gain=0.03)
        self.assertIsNotNone(hearing.learnt())
        self.assertTrue(18 <= hearing.line(played.now - 1) <= 32, hearing.learnt())
        self.assertTrue(speech.dropped, "a person 10 dB below the bot is heard")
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
            bot.speech.frame()
            for key in ("anna#1", "anna#2"):  # the second began before the first was judged
                bot.speech.pause(key)
            about = {"session": "anna", "during": True, "stamp": bot.speech.playing}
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

    def test_a_late_question_leaves_a_newer_answer_alone(self):
        # The reviewer's race: Anna's sound is judged slowly; meanwhile her answer ends and the
        # next one (to Ben) begins, at the same generation. The verdict must not cut that one.
        log = []

        def transcribe(pcm, language, detect=True):
            time.sleep(0.5)
            return "And why is that?", language

        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, None, transcribe, None, lambda: {})
        bot.log = log.append
        bot.cues = {}
        saved = call.JUDGE_SECONDS
        call.JUDGE_SECONDS = 0.1

        async def run():
            speech = bot.speech
            generation = speech.generation
            speech.begin()
            speech.say(b"\x01\x00" * 960 * 5, generation, "Answer one.")
            speech.frame()
            speech.pause("anna#1")
            bot.judge(b"x", bot.clock(), {"session": "anna", "during": True, "key": "anna#1",
                                          "stamp": speech.playing})
            await asyncio.sleep(0.15)  # going on after JUDGE_SECONDS
            for _ in range(6):
                speech.frame()  # answer one said to its end
            speech.begin()
            speech.say(b"\x01\x00" * 960 * 50, speech.generation, "Answer to Ben's question.")
            for _ in range(3):
                speech.frame()
            await asyncio.sleep(0.6)  # the verdict on Anna's sound comes: a question
            return speech.speaking(), speech.generation == generation

        try:
            self.assertEqual(asyncio.run(run()), (True, True), log)
        finally:
            call.JUDGE_SECONDS = saved
        self.assertEqual([line for line in log if line.startswith("stopped speaking")], [])
        self.assertEqual(bot.utterances.qsize(), 1, "her question is still answered")

    def test_the_bot_waits_for_a_person_already_speaking(self):
        played = Played(heard="And how many people live there?")
        person = to_16k(voice_like(4.0, 5), 2.0)

        async def run():
            for i in range(400):
                if i == 50:  # 1 s into the person's speech, the answer to their earlier question comes
                    played.bot.speech.begin()
                    played.bot.speech.say(voice_like(2.0, 1), played.bot.speech.generation, "The answer to the first question.")
                sound = person[i * 640:(i + 1) * 640]
                await played.tick(sound if len(sound) == 640 else SILENT_16K)

        asyncio.run(run())
        audible = sum(frame != b"\x00\x00" * 960 for frame in played.played[51:200])
        self.assertLess(audible, 15, "not over the person (only until the hold)")
        self.assertEqual(played.bot.speech.dropped, set(), "the answer is not dropped for them: said after")
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), 100, "said whole")
        self.assertEqual(played.bot.utterances.qsize(), 1, "their question is asked")

    def test_the_answer_they_waited_for_is_kept_when_they_go_on(self):
        # The person asks, goes on (the answer arrives: the bot waits), pauses briefly and goes
        # on again while their second sentence is still judged: the answer they never heard is
        # kept, and said once they are done.
        played = Played(heard=["And how many people live there?", "And is it expensive to live there?"])
        played.whisper_seconds = 0.7
        played.bot.clock = time.monotonic
        second = to_16k(voice_like(2.0, 5), 2.0)
        person = second + b"\x00\x00" * int(16000 * 1.0) + to_16k(voice_like(1.5, 6), 2.0)

        async def run():
            for i in range(700):
                if i == 50:
                    played.bot.speech.begin()
                    played.bot.speech.say(voice_like(2.0, 1), played.bot.speech.generation, "The answer to the first question.")
                sound = person[i * 640:(i + 1) * 640]
                await played.tick(sound if len(sound) == 640 else SILENT_16K, wait=False)
                await asyncio.sleep(0.02)

        asyncio.run(run())
        self.assertEqual(played.bot.speech.dropped, set(), played.log)
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), 100, "said whole, after them")

    def real_time(self, played, person, arrive=None, ticks=700):
        """Ticks in real time (Whisper's verdicts take played.whisper_seconds): the person's
        16 kHz PCM; the answer to their earlier question arrives at tick arrive."""
        played.bot.clock = time.monotonic

        async def run():
            for i in range(ticks):
                if i == arrive:
                    played.bot.speech.begin()
                    played.bot.speech.say(voice_like(2.0, 1), played.bot.speech.generation, "The answer to the first question.")
                sound = person[i * 640:(i + 1) * 640]
                await played.tick(sound if len(sound) == 640 else SILENT_16K, wait=False)
                await asyncio.sleep(0.02)

        asyncio.run(run())

    def test_a_question_right_after_a_mhm_over_the_answer_stops_it(self):
        for first in ("Mhm.", ""):  # a listener's sound, or a cough Whisper writes as nothing
            played = Played(heard=[first, "And what about Bonn?"])
            played.whisper_seconds = 0.7
            played.bot.parts = 4
            played.bot.speech.begin()
            for k in range(4):
                played.bot.speech.say(voice_like(1.5, k), played.bot.speech.generation, "Part %d of the answer." % k)
            person = (b"\x00\x00" * 16000 + to_16k(voice_like(0.7, 5), 2.0) + b"\x00\x00" * int(16000 * 0.9)
                      + to_16k(voice_like(1.2, 6), 2.0))
            self.real_time(played, person)
            self.assertEqual(played.bot.speech.dropped, {played.bot.speech.answers}, (first, played.log))
            self.assertLess(sum(frame != b"\x00\x00" * 960 for frame in played.played), 150, first)

    def test_a_question_right_after_another_persons_mhm_stops_the_answer(self):
        played = Played(heard=["Mhm.", "And what about Bonn?"])
        played.whisper_seconds = 0.7
        played.bot.clock = time.monotonic
        played.bot.speech.clock = time.monotonic
        played.bot.parts = 4
        ben = call.Hearing(played.bot, "ben12345", lambda frame: call.rms(frame) > 200)
        ben_says = b"\x00\x00" * 16000 + to_16k(voice_like(0.7, 5), 2.0)
        anna_says = b"\x00\x00" * int(16000 * 2.0) + to_16k(voice_like(1.2, 6), 2.0)  # 0.3 s after Ben's "Mhm"

        async def run():
            played.bot.speech.begin()
            for k in range(4):
                played.bot.speech.say(voice_like(1.5, k), played.bot.speech.generation, "Part %d of the answer." % k)
            for i in range(700):
                played.played.append(played.bot.speech.frame())
                for hearing, pcm in ((played.hearing, anna_says), (ben, ben_says)):
                    sound = pcm[i * 640:(i + 1) * 640]
                    hearing.feed(sound if len(sound) == 640 else SILENT_16K)
                await asyncio.sleep(0.02)

        asyncio.run(run())
        self.assertEqual(played.bot.speech.dropped, {1}, played.log)

    def three(self, people, heard, arrive=0, parts=4, part_seconds=1.5, second=None, whisper=0.7, ticks=500):
        """People (16 kHz PCM each, the first is played.hearing) in real time; the answer (parts)
        arrives at tick arrive, another at tick second."""
        played = Played(heard=list(heard))
        played.whisper_seconds = whisper
        played.bot.clock = time.monotonic
        played.bot.speech.clock = time.monotonic
        played.bot.parts = parts
        hearings = [played.hearing] + [call.Hearing(played.bot, "p%d_345678" % n, lambda frame: call.rms(frame) > 200)
                                       for n in range(1, len(people))]

        async def run():
            for i in range(ticks):
                if i == arrive:
                    played.bot.speech.begin()
                    for k in range(parts):
                        played.bot.speech.say(voice_like(part_seconds, k), played.bot.speech.generation, "Part %d of the answer." % k)
                if second is not None and i == second:
                    played.bot.speech.begin()
                    played.bot.speech.say(voice_like(2.0, 9), played.bot.speech.generation, "A second answer.")
                played.played.append(played.bot.speech.frame())
                for hearing, pcm in zip(hearings, people):
                    sound = pcm[i * 640:(i + 1) * 640]
                    hearing.feed(sound if len(sound) == 640 else SILENT_16K)
                await asyncio.sleep(0.02)

        asyncio.run(run())
        return played

    def test_a_cough_while_the_bot_waits_for_someone_lends_no_answer_to_a_question(self):
        # The bot waits for Ben (his speech came first); Carl coughs; Anna asks: Ben's answer is
        # not hers to stop, it is said once Ben is done.
        def silence(seconds):
            return b"\x00\x00" * int(16000 * seconds)

        played = self.three([silence(1.8) + to_16k(voice_like(1.2, 6), 2.0), to_16k(voice_like(2.0, 5), 2.0),
                             silence(1.2) + to_16k(voice_like(0.15, 7), 2.0)],
                            ["Tell me more.", "And what about Bonn?"], arrive=50)
        self.assertEqual(played.bot.speech.dropped, set(), played.log)

    def test_a_question_as_the_next_answer_begins_stops_that_one(self):
        # Ben's "Mhm" at the first answer's end; the second has just begun when Anna asks.
        def silence(seconds):
            return b"\x00\x00" * int(16000 * seconds)

        played = self.three([silence(4.6 + 0.6 + 1.3) + to_16k(voice_like(1.2, 6), 2.0), silence(4.6) + to_16k(voice_like(0.6, 5), 2.0)],
                            ["Mhm.", "And what about Bonn?"], parts=2, part_seconds=2.5, second=1, whisper=0.2)
        self.assertEqual(played.bot.speech.dropped, {2}, played.log)

    def test_a_third_sentence_keeps_the_answer_that_came_as_the_second_ended(self):
        played = Played(heard=["And how many people live there?", "And is it expensive to live there?"])
        played.whisper_seconds = 0.7
        person = to_16k(voice_like(2.0, 5), 2.0) + b"\x00\x00" * 16000 + to_16k(voice_like(1.5, 6), 2.0)
        self.real_time(played, person, arrive=135)  # in the last moments of the silence that ends the second
        self.assertEqual(played.bot.speech.dropped, set(), played.log)
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), 100)

    def test_a_question_over_the_answer_whisper_fails_on_is_not_lost(self):
        played = Played(heard="What about Bonn?")

        def broken(pcm, language, detect=True):
            raise RuntimeError("the model broke")

        played.bot.transcribe = broken
        self.answer(played)
        question = to_16k(voice_like(1.0, 7), 2.0)
        self.play(played, lambda i: question[(i - 60) * 640:(i - 59) * 640] if 60 <= i < 110 else None)
        self.assertTrue(any(line.startswith("could not write down what anna56 said") for line in played.log), played.log)
        self.assertEqual(played.bot.utterances.qsize(), 1, "written down again by answer()")
        utterance, ended, about = played.bot.utterances.get_nowait()
        asked = []
        played.bot.ask = lambda text: asked.append(text) or "Sure."
        played.bot.transcribe = lambda pcm, language, detect=True: ("Mhm.", language)  # Whisper works again: a "mhm"
        answer, _, _ = asyncio.run(played.bot.answer(utterance, ended, about))
        self.assertEqual((asked, answer), ([], ""), "the checks the judge could not make are made")
        played.bot.transcribe = broken  # and when Whisper fails again: said to have failed
        answer, _, _ = asyncio.run(played.bot.answer(utterance, ended, about))
        self.assertEqual(answer, call.saying("failed", "en"))

    def test_a_monologue_cut_at_30_s_keeps_the_answer_it_waited_with(self):
        played = Played(heard=["And then I wanted to ask about the trains.", "So what do you think about that?"])
        person = to_16k(voice_like(40.0, 5), 2.0)

        async def run():
            for i in range(2600):
                if i == 100:
                    played.bot.speech.begin()
                    played.bot.speech.say(voice_like(2.0, 1), played.bot.speech.generation, "The answer to the first question.")
                sound = person[i * 640:(i + 1) * 640]
                await played.tick(sound if len(sound) == 640 else SILENT_16K)

        asyncio.run(run())
        self.assertEqual(played.bot.speech.dropped, set(), played.log)
        self.assertEqual(sum(frame != b"\x00\x00" * 960 for frame in played.played), 100)

    def test_a_short_ja_over_the_end_of_its_question_is_heard(self):
        played = Played(heard="Ja.")
        sound = [to_16k(voice_like(0.02, 9 + i), 2.0) for i in range(15)]

        async def run():
            played.bot.speech.begin()
            played.bot.speech.say(voice_like(1.0, 1), played.bot.speech.generation, "Soll ich dir mehr erzählen?")
            start = 50 - int(0.3 / 0.02)
            for i in range(250):
                await played.tick(sound[i - start] if start <= i < start + 15 else SILENT_16K)

        asyncio.run(run())
        self.assertEqual(played.bot.utterances.qsize(), 1, played.log)

    def test_no_one_moment_while_someone_speaks(self):
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, None, None,
                        lambda text, language: text.encode(), lambda: {})
        bot.speech = Recorder()
        bot.log = lambda message: None
        hearing = call.Hearing(bot, "anna5678", lambda frame: True)
        bot.hearings["anna5678"] = hearing
        hearing.segmenter.speech, hearing.segmenter.confirmed = bytearray(), True  # they are speaking
        saved = call.THINKING_SECONDS, call.PULSE_SECONDS
        call.THINKING_SECONDS, call.PULSE_SECONDS = 0.05, 0.1

        async def run():
            work = asyncio.ensure_future(asyncio.sleep(0.6))
            waiting = asyncio.ensure_future(bot.wait_for(work, bot.clock()))
            await asyncio.sleep(0.3)
            spoken_while_they_speak = list(bot.speech.said)
            hearing.segmenter.speech = None  # they stopped
            await waiting
            return spoken_while_they_speak, list(bot.speech.said)

        try:
            during, after = asyncio.run(run())
        finally:
            call.THINKING_SECONDS, call.PULSE_SECONDS = saved
        self.assertEqual(during, [])
        self.assertIn(b"One moment.", after)

    def test_a_short_answer_counts_while_the_bot_is_quiet(self):
        for seconds in (0.3, 0.45):
            played = Played(heard="Ja.")
            sound = self.burst(seconds)
            self.play(played, lambda i: sound[i - 10] if 10 <= i < 10 + len(sound) else None, ticks=120)
            self.assertEqual(played.bot.utterances.qsize(), 1, seconds)
            _, _, about = played.bot.utterances.get_nowait()
            self.assertTrue(about["short"], seconds)
        played = Played()
        played.bot.speech.say(voice_like(3.0, 2), 0)
        sound = self.burst(0.3)
        self.play(played, lambda i: sound[i - 50] if 50 <= i < 65 else None, ticks=200)
        self.assertEqual(played.bot.utterances.qsize(), 0, "over the bot a short sound is noise")

    def test_a_late_question_stops_the_answer_it_was_asked_over(self):
        # The other way round: a newer saying ("One moment" for a question queued meanwhile)
        # begins while the held answer still plays. The question stops the held answer only.
        log = []

        def transcribe(pcm, language, detect=True):
            time.sleep(0.4)
            return "Stop, what about Bonn?", language

        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, None, transcribe, None, lambda: {})
        bot.log = log.append
        bot.cues = {}
        saved = call.JUDGE_SECONDS
        call.JUDGE_SECONDS = 0.1

        async def run():
            speech = bot.speech
            generation = speech.generation
            speech.begin()
            speech.say(b"\x01\x00" * 960 * 200, generation, "Answer one, long.")
            for _ in range(5):
                speech.frame()
            speech.pause("anna#1")
            bot.judge(b"x", bot.clock(), {"session": "anna", "during": True, "key": "anna#1",
                                          "stamp": speech.playing})
            await asyncio.sleep(0.1)
            speech.begin()
            speech.say(b"\x02\x00" * 960 * 20, speech.generation, "One moment.")
            await asyncio.sleep(0.6)  # the verdict: a question
            return speech.unsaid(), speech.frame()[:2]

        try:
            unsaid, next_frame = asyncio.run(run())
        finally:
            call.JUDGE_SECONDS = saved
        self.assertAlmostEqual(unsaid, 0.4, places=2, msg="the held answer dropped, one moment kept")
        self.assertEqual(next_frame, b"\x02\x00")
        self.assertEqual(len([line for line in log if line.startswith("stopped speaking")]), 1, log)

    def test_a_question_stops_the_held_answer_still_being_made(self):
        speech = call.Speech()
        answer = speech.begin()
        speech.say(b"\x01\x00" * 960 * 2, 0, "Part one.", answer)
        speech.pending = True  # the next parts still being made
        speech.frame()
        self.assertIsNotNone(speech.drop(speech.playing))
        self.assertFalse(speech.say(b"\x01\x00" * 960, 0, "Part two.", answer), "its later parts are not said")
        newer = speech.begin()
        self.assertTrue(speech.say(b"\x02\x00" * 960, 0, "Another answer.", newer))
        self.assertIsNone(speech.drop(answer), "nothing of it left")
        self.assertTrue(speech.speaking())

    def test_a_person_10_db_below_the_bot_still_stops_it(self):
        for echo_gain in (0.0, 0.03):  # good echo cancellation, or its echo 30 dB down
            played = Played()
            generation = self.answer(played)
            sound = self.burst(1.0, gain=0.316, seed=20)
            self.play(played, lambda i: sound[i - 75] if 75 <= i < 125 else None, echo_gain=echo_gain)
            self.assertTrue(played.bot.speech.dropped, (echo_gain, played.log))
            self.assertEqual(len(played.lines("stopped speaking")), 1, played.log)

    def test_the_echo_level_is_learnt_so_a_quiet_person_is_heard(self):
        def quiet_question(played):
            sound = self.burst(1.0, gain=0.18, seed=30)  # about 15 dB below the bot, after 2.5 s of it
            self.play(played, lambda i: sound[i - 125] if 125 <= i < 175 else None)

        played = Played()
        generation = self.answer(played)
        quiet_question(played)
        self.assertTrue(played.bot.speech.dropped, "with no echo coming back, a quiet person is heard")
        saved = call.ECHO_LEARN
        call.ECHO_LEARN = 10 ** 6  # never learnt: the fixed line, CALL_ECHO_DB
        try:
            played = Played()
            generation = self.answer(played)
            quiet_question(played)
            self.assertEqual(played.bot.speech.dropped, set(), "the fixed line alone would not hear them")
        finally:
            call.ECHO_LEARN = saved


class LooseEndsTest(unittest.TestCase):
    """The small things around a hold: its tone, its end when audio stops, the keys, the
    counters, closing, the limit of CALL_BARGE_IN_MS."""

    def bot(self):
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"},
                        lambda text: "You are welcome.", lambda pcm, language, detect=True: ("Danke!", language),
                        lambda text, language: text.encode(), lambda: {})
        bot.log = lambda message: None
        return bot

    def test_the_heard_tone_plays_while_the_bot_is_held(self):
        bot = self.bot()
        bot.speech.say(b"\x01\x00" * 960 * 10, 0)
        bot.speech.pause("anna#1")
        bot.cue("heard")
        tone = bot.cues["heard"]
        self.assertEqual(bot.speech.frame(), tone[:1920], "at once, though held")
        bot.cue("waiting")
        rest = b"".join(bot.speech.frame() for _ in range(20))
        self.assertTrue(rest.startswith(tone[1920:]), "the heard tone to its end")
        self.assertIn(bot.cues["waiting"][:1920], rest, "then the tick, also while held")

    def test_a_hold_ends_when_no_more_audio_comes(self):
        bot = self.bot()
        bot.speech.say(b"\x01\x00" * 960 * 500, 0)
        hearing = call.Hearing(bot, "anna5678", lambda frame: True)
        loud = b"\x10\x27" * 320

        async def run():
            for _ in range(30):  # 600 ms of speech: confirmed, then the connection stalls
                hearing.feed(loud)
            held = bot.speech.held()
            await asyncio.sleep(call.HOLD_SECONDS + 0.7)
            return held, bot.speech.held()

        saved = call.ECHO_DB
        call.ECHO_DB = 0
        try:
            self.assertEqual(asyncio.run(run()), (True, False))
        finally:
            call.ECHO_DB = saved

    def test_hold_keys_are_unique_per_hearing(self):
        bot = self.bot()
        bot.speech.say(b"\x01\x00" * 960 * 500, 0)
        first, again = (call.Hearing(bot, "anna5678", lambda frame: True) for _ in range(2))
        for hearing in (first, again):
            hearing.feed(b"\x10\x27" * 320 * 8)
        self.assertNotEqual(first.key, again.key, "a new offer of the same session")
        first.release()
        self.assertTrue(bot.speech.held(), "the old one lets go of its own hold only")

    def test_the_time_limit_forgets_every_hold(self):
        speech = call.Speech()
        speech.pause("anna#1", 1)
        speech.clear(resume=True)
        self.assertEqual((speech.pausers, speech.stamps), (set(), {}))

    def test_a_hold_counts_from_its_first_let_go(self):
        now = [10.0]
        speech = call.Speech(clock=lambda: now[0])
        speech.pause("anna#1", 1)
        speech.resume("anna#1")  # the verdict
        now[0] = 10.5
        speech.resume("anna#1")  # the judge's timer, later: no new let-go
        now[0] = 10.7
        self.assertFalse(speech.holds("anna#1", call.ECHO_SECONDS))

    def test_a_clear_ends_the_answer(self):
        speech = call.Speech()
        speech.begin()
        speech.say(b"\x01\x00" * 960 * 3, 0)
        speech.frame()
        self.assertTrue(speech.in_part)
        speech.clear()
        self.assertFalse(speech.in_part)

    def test_nothing_is_said_after_the_goodbye(self):
        said = []

        def voice(text, language):
            time.sleep(0.2)
            return b"\x01\x00" * 960 * 40  # 0.8 s each part

        def ask(text):
            time.sleep(1.6)  # the answer comes while the bot says goodbye
            return "Berlin. It has been the capital since 1990, and before that of Prussia and the German Empire."

        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, ask,
                        lambda pcm, language, detect=True: ("What is the capital?", "en"), voice, lambda: {})
        bot.cues = {}
        bot.log = lambda message: None
        original = bot.say

        async def say(text, language, **options):
            first = await original(text, language, **options)
            if first is not None:
                said.append(text)
            return first

        bot.say = say
        saved = call.MAX_MINUTES, call.THINKING_SECONDS
        call.MAX_MINUTES, call.THINKING_SECONDS = 0.5 / 60, 10

        async def run():
            await bot.utterances.put((b"\x00\x00" * 8000, bot.clock(), {}))
            tasks = [asyncio.ensure_future(bot.think()), asyncio.ensure_future(bot.watch())]

            async def pump():
                while not bot.stopped.is_set():
                    bot.speech.frame()
                    await asyncio.sleep(0.02)

            tasks.append(asyncio.ensure_future(pump()))
            await asyncio.wait_for(bot.stopped.wait(), 10)
            await asyncio.sleep(1.0)  # the answer came meanwhile
            for task in tasks:
                task.cancel()

        try:
            asyncio.run(run())
        finally:
            call.MAX_MINUTES, call.THINKING_SECONDS = saved
        self.assertEqual(said, [call.saying("bye", "en")])

    def test_no_tick_after_the_goodbye(self):
        bot = self.bot()
        bot.leaving = True
        bot.cue("waiting")
        self.assertFalse(bot.speech.speaking())

    def test_a_short_sound_counts_only_when_the_bot_is_quiet_for_a_while(self):
        def heard(setup, seconds=0.3):
            """A short sound at once; at 0.8 s (before it ends, at 1.1 s) setup(speech)."""
            played = Played(heard="Ja.")
            sound = [to_16k(voice_like(0.02, 9 + i), 2.0) for i in range(int(seconds / 0.02))]
            asyncio.run(self.run_ticks(played, sound, setup))
            return played.bot.utterances.qsize(), played.log

        def tail(speech):  # the bot made a sound just before: its echo may still come
            speech.say(b"\x10\x27" * 960 * 3)

        def gap(speech):  # parts of an answer still being made
            speech.pending = True

        self.assertEqual(heard(lambda speech: None)[0], 1, "quiet: a short answer")
        self.assertEqual(heard(tail)[0], 0, "its own echo may come: no short answer")
        self.assertEqual(heard(gap)[0], 0, "between its parts: no short answer")
        count, log = heard(lambda speech: None, 0.15)
        self.assertEqual(count, 0, "a click is no answer")
        self.assertTrue(any(line.startswith("1 short sound(s) from anna56") for line in log), log)

    def run_ticks(self, played, sound, setup):
        async def run():
            for i in range(80):
                if i == 40:
                    setup(played.bot.speech)
                await played.tick(sound[i] if i < len(sound) else None)

        return run()

    def test_one_moment_waits_only_for_confirmed_speech_and_not_busily(self):
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, None, None,
                        lambda text, language: text.encode(), lambda: {})
        bot.speech = Recorder()
        bot.log = lambda message: None
        hearing = call.Hearing(bot, "anna5678", lambda frame: True)
        bot.hearings["anna5678"] = hearing
        hearing.segmenter.speech = bytearray()  # a sound began, not (yet) speech
        asked = []
        listening = bot.listening

        def counted():
            asked.append(True)
            return listening()

        bot.listening = counted
        saved = call.THINKING_SECONDS, call.PULSE_SECONDS
        call.THINKING_SECONDS, call.PULSE_SECONDS = 0.05, 0.1

        async def run():
            await bot.wait_for(asyncio.ensure_future(asyncio.sleep(0.2)), bot.clock())
            unconfirmed = list(bot.speech.said)
            bot.speech.said.clear()
            hearing.segmenter.confirmed = True
            asked.clear()
            await bot.wait_for(asyncio.ensure_future(asyncio.sleep(0.5)), bot.clock())
            return unconfirmed, list(bot.speech.said), len(asked)

        try:
            unconfirmed, confirmed, checks = asyncio.run(run())
        finally:
            call.THINKING_SECONDS, call.PULSE_SECONDS = saved
        self.assertIn(b"One moment.", unconfirmed, "a sound that is not speech: one moment all the same")
        self.assertNotIn(b"One moment.", confirmed)
        self.assertLess(checks, 15, "asked again once a pulse, not in a busy loop")

    def test_after_the_goodbye_nothing_but_it_is_said(self):
        bot = self.bot()
        bot.leaving = True

        async def run():
            refused = await bot.say("One moment.", "en")
            said = await bot.say("Goodbye!", "en", remember=False, last=True)
            bot.cue("waiting")
            return refused, said

        refused, said = asyncio.run(run())
        self.assertIsNone(refused)
        self.assertIsNotNone(said)
        self.assertEqual(bot.speech.unsaid(), len(b"Goodbye!") / 2 / call.SAMPLE_RATE, "the goodbye alone, no tick")

    def test_the_bot_leaves_on_time_when_its_line_plays_nothing(self):
        bot = self.bot()
        bot.speak = lambda text, language: b"\x01\x00" * 960 * 10
        saved = call.MAX_MINUTES, call.BYE_GRACE
        call.MAX_MINUTES, call.BYE_GRACE = 0.5 / 60, 0.2

        async def run():
            began = time.monotonic()
            watching = asyncio.ensure_future(bot.watch())
            await asyncio.wait_for(bot.stopped.wait(), 5)  # nothing takes its frames
            watching.cancel()
            return time.monotonic() - began

        try:
            self.assertLess(asyncio.run(run()), 3)
        finally:
            call.MAX_MINUTES, call.BYE_GRACE = saved

    def asked(self, heard, language="de"):
        """What is asked for these (session, seconds later, text, language found) utterances."""
        asked = []
        texts = iter(heard)
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": language},
                        lambda text: asked.append(text) or "Gut.", lambda pcm, language, detect=True: next(texts)[2:],
                        lambda text, language: text.encode(), lambda: {})
        bot.log = lambda message: None

        async def run():
            now = bot.clock()
            for session, later, _, _ in heard:  # one after the other, as think() takes them
                await bot.answer(b"", now + later, {"session": session})

        asyncio.run(run())
        return asked, bot.language

    def test_the_same_question_from_two_devices_is_asked_once(self):
        question = "What is the capital of Germany?"
        self.assertEqual(self.asked([("laptop", 0, question, "en"), ("phone", 0.2, question, "en")])[0], [question])
        self.assertEqual(self.asked([("laptop", 0, question, "en"), ("phone", 3, question, "en")])[0], [question, question],
                         "asked again later: asked again")
        self.assertEqual(self.asked([("laptop", 0, question, "en"), ("laptop", 0.2, question, "en")])[0], [question, question],
                         "said twice on the same device: the person asks again")

    def test_a_short_question_does_not_change_the_calls_language(self):
        self.assertEqual(self.asked([("laptop", 0, "Okay, stop.", "en")])[1], "de")
        self.assertEqual(self.asked([("laptop", 0, "Can you tell me tomorrow's weather?", "en")])[1], "en")

    def test_a_question_still_asked_is_not_waited_for_once_the_call_ends(self):
        stop = threading.Event()
        stop.set()
        ask = call.asker(lambda method, path, body=None, user="": {"id": "t"} if method == "POST" else {"state": "running"},
                         "anna", "c", poll=0.01, timeout=30)
        began = time.monotonic()
        with self.assertRaises(call.AskError):
            ask("x", stop=stop)
        self.assertLess(time.monotonic() - began, 1)

    def test_settings_that_are_no_numbers_or_too_small_are_safe(self):
        os.environ["CALL_TEST_SETTING"] = "fast"
        try:
            self.assertEqual(call.setting("CALL_TEST_SETTING", 2.5, 0.5), 2.5)
            os.environ["CALL_TEST_SETTING"] = "0"
            self.assertEqual(call.setting("CALL_TEST_SETTING", 2.5, 0.5), 0.5)
            for value in ("nan", "inf", "-inf"):
                os.environ["CALL_TEST_SETTING"] = value
                self.assertEqual(call.setting("CALL_TEST_SETTING", 2.5, 0.5), 2.5, value)
        finally:
            del os.environ["CALL_TEST_SETTING"]

    def test_whisper_failing_on_the_only_question_is_said(self):
        log = []

        def broken(pcm, language, detect=True):
            raise RuntimeError("the model broke")

        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, lambda text: "Paris.", broken,
                        lambda text, language: b"", lambda: {})
        bot.log = log.append
        answer, _, _ = asyncio.run(bot.answer(b"", bot.clock(), {}))
        self.assertEqual(answer, call.saying("failed", "en"))
        self.assertTrue(any(line.startswith("could not write down") for line in log), log)
        asked = []
        bot.ask = lambda text: asked.append(text) or "Bonn."
        answer, _, _ = asyncio.run(bot.answer(b"", bot.clock(), {"judged": True, "first": ("What about Bonn?", "en")}))
        self.assertEqual((asked, answer), (["What about Bonn?"], "Bonn."), "a judged question keeps its first transcript")

    def test_an_answer_with_nothing_to_say_is_said_to_have_failed(self):
        log = []
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, lambda text: "😊 ---",
                        lambda pcm, language, detect=True: ("What now?", "en"), lambda text, language: b"", lambda: {})
        bot.log = log.append
        answer, _, _ = asyncio.run(bot.answer(b"", bot.clock(), {}))
        self.assertEqual(answer, call.saying("failed", "en"))
        self.assertIn("no answer: nothing in it to say", log)

    def test_short_sounds_are_logged_once_in_10_s_with_their_count(self):
        bot = self.bot()
        now = [100.0]
        bot.clock = lambda: now[0]
        log = []
        bot.log = log.append
        hearing = call.Hearing(bot, "anna5678", lambda frame: call.rms(frame) > 200)
        click = b"\x10\x27" * 480 * 5 + b"\x00\x00" * 480 * 30  # 150 ms of voice, then silence: noise
        silent = call.ECHO_DB
        call.ECHO_DB = 0
        try:
            for later in (0, 1, 2, 12):
                now[0] = 100 + later
                hearing.feed(click)
            hearing.flush()
        finally:
            call.ECHO_DB = silent
        self.assertEqual(log, ["1 short sound(s) from anna56: no question", "3 short sound(s) from anna56: no question"])

    def test_a_short_sound_over_the_bot_counts_only_over_the_end_of_its_question(self):
        def queued(part, left=0.3, more=False, barge_in=400, seconds=1.0):
            played = Played(heard="Doch, gerne.")  # no listener's sound: a question whenever it counts
            sound = [to_16k(voice_like(0.02, 9 + i), 2.0) for i in range(15)]
            saved = call.BARGE_IN_MS
            call.BARGE_IN_MS = barge_in

            async def run():
                played.bot.speech.begin()
                played.bot.speech.say(voice_like(seconds, 1), played.bot.speech.generation, part)
                if more:
                    played.bot.speech.say(voice_like(0.3 if more == "short" else 1.0, 2), played.bot.speech.generation, "Ja.")
                start = int(seconds / 0.02) - int(left / 0.02)
                for i in range(250):
                    await played.tick(sound[i - start] if start <= i < start + 15 else SILENT_16K)

            try:
                asyncio.run(run())
            finally:
                call.BARGE_IN_MS = saved
            return played.bot.utterances.qsize()

        self.assertEqual(queued("Soll ich dir mehr erzählen?"), 1)
        self.assertEqual(queued("Das ist alles."), 0, "over a statement: noise")
        self.assertEqual(queued("Soll ich dir mehr erzählen?", left=0.8), 0, "too much of the question left")
        self.assertEqual(queued("Soll ich dir mehr erzählen?", more=True), 0, "more parts to come")
        self.assertEqual(queued("Soll ich dir mehr erzählen?", more="short"), 0, "a part to come, however short")
        self.assertEqual(queued("Soll ich dir das alles erzählen, und noch mehr dazu?", left=1.4, barge_in=0, seconds=3.0), 0,
                         "not held, it talks on: in the middle of its question")

    def test_a_question_while_another_person_holds_the_waiting_bot_drops_nothing(self):
        # Ben is speaking as the answer comes (the bot waits for him, nothing of it heard);
        # Anna's question then is over nothing she heard.
        played = Played(heard="What about Bonn?")
        played.bot.parts = 1
        played.bot.speech.begin()
        played.bot.speech.say(voice_like(2.0, 1), played.bot.speech.generation, "The answer.")
        played.bot.speech.pause("ben#1")
        question = to_16k(voice_like(1.0, 7), 2.0)

        async def run():
            for i in range(150):
                await played.tick(question[(i - 10) * 640:(i - 9) * 640] if 10 <= i < 60 else None)

        asyncio.run(run())
        self.assertEqual(played.bot.speech.dropped, set(), played.log)
        self.assertEqual(played.bot.utterances.qsize(), 1)

    def test_a_second_device_hears_the_answer_another_holds(self):
        # The bot just played (ben's sound holds it now): anna, who heard it, stops it.
        played = Played(heard="What about Bonn?")
        played.bot.parts = 4
        played.bot.speech.begin()
        for k in range(4):
            played.bot.speech.say(voice_like(1.0, k), played.bot.speech.generation, "Part %d of the answer." % k)
        ben = call.Hearing(played.bot, "ben12345", lambda frame: call.rms(frame) > 200)
        question = to_16k(voice_like(1.0, 7), 2.0)
        cough = to_16k(voice_like(0.2, 8), 2.0)

        async def run():
            for i in range(250):
                played.played.append(played.bot.speech.frame())
                played.now += 0.02
                ben.feed(cough[(i - 50) * 640:(i - 49) * 640] if 50 <= i < 60 else SILENT_16K)
                played.hearing.feed(question[(i - 57) * 640:(i - 56) * 640] if 57 <= i < 107 else SILENT_16K)
                await asyncio.sleep(0)
                judging = played.judging()
                if judging:
                    await asyncio.wait(judging)

        asyncio.run(run())
        self.assertEqual(played.bot.speech.dropped, {played.bot.speech.answers}, played.log)

    def test_a_dropped_answer_leaves_no_words_and_no_report(self):
        bot = self.bot()
        log = []
        bot.log = log.append

        async def run():
            bot.speak = lambda text, language: b"\x01\x00" * 960 * 3
            await bot.say("Part one. It has been the capital since 1990, and before that of Prussia and the German Empire.", "en")
            first = bot.speech.playing if bot.speech.frame() else None
            newer = bot.speech.begin()
            bot.speech.say(b"\x02\x00" * 960 * 3, bot.speech.generation, "A newer answer.", newer)
            bot.speech.drop(bot.speech.playing)
            while bot.speech.speaking():
                bot.speech.frame()
            await asyncio.sleep(0.3)
            return first

        asyncio.run(run())
        played = [text for _, text in bot.speech.played]
        self.assertEqual(played, ["Part one.", "A newer answer."], "the dropped part's words never played")
        self.assertEqual([line for line in log if line.startswith("said")], [], "no report of a dropped answer")

    def test_a_tone_after_the_answer_is_no_answer_to_stop(self):
        bot = self.bot()
        log = []
        bot.log = log.append
        answer = bot.speech.begin()
        bot.speech.say(b"\x01\x00" * 960 * 2, 0, "Done.", answer)
        bot.speech.frame()
        bot.speech.frame()  # said to its end
        bot.cue("waiting")
        bot.speech.frame()  # the tick plays
        bot.interrupted("ben12345", bot.speech.playing)
        self.assertEqual(log, [], "the rest of a tick is no answer stopped")

    def test_a_question_in_a_gap_of_the_answer_says_so(self):
        bot = self.bot()
        log = []
        bot.log = log.append
        answer = bot.speech.begin()
        bot.speech.say(b"\x01\x00" * 960, 0, "Part one.", answer)
        bot.speech.pending = True  # part two still being made: a gap
        bot.speech.frame()
        bot.speech.frame()
        bot.interrupted("ben12345", bot.speech.playing)
        self.assertEqual(len(log), 1, "stopped: its next part is not said")
        self.assertTrue(log[0].startswith("stopped speaking"), log)
        self.assertFalse(bot.speech.say(b"\x01\x00" * 960, 0, "Part two.", answer))

    def test_parts_belong_to_their_answer_while_another_begins(self):
        bot = self.bot()

        def voice(text, language):
            time.sleep(0.1)
            return text.encode()

        async def run():
            bot.speak = voice
            saying = asyncio.ensure_future(bot.say("Hello. It has been the capital since 1990, and before that of Prussia "
                                                   "and the German Empire.", "en"))
            await asyncio.sleep(0.05)
            answer = bot.speech.answers
            bot.speech.begin()  # another saying begins meanwhile (the goodbye, an answer)
            await saying
            return answer

        answer = asyncio.run(run())
        self.assertEqual({number for _, _, number in bot.speech.starts}, {answer}, "both parts tagged with their answer")

    def test_closing_stops_the_call(self):
        bot = self.bot()
        asyncio.run(bot._close())  # pylint: disable=protected-access
        self.assertTrue(bot.stopped.is_set())
        self.assertTrue(bot.closing.is_set(), "a question still asked is not waited for")

    def test_a_part_piper_cannot_voice_is_skipped_and_the_call_goes_on(self):
        log, asked = [], []

        def voice(text, language):
            if text.startswith("Broken"):
                raise RuntimeError("# channels not specified")
            return text.encode()

        def ask(text):
            asked.append(text)
            return "Broken part. It has been the capital since 1990, and before that of Prussia and the German Empire."

        transcripts = iter(["What is the capital?", "And of France?"])
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, ask,
                        lambda pcm, language, detect=True: (next(transcripts), "en"), voice, lambda: {})
        bot.speech = Recorder()
        bot.log = log.append
        bot.cues = {}

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            for _ in range(2):
                await bot.utterances.put((b"", bot.clock(), {}))
                for _ in range(100):
                    await asyncio.sleep(0.01)
                    if bot.utterances.empty() and len(bot.speech.said) >= len(asked):
                        break
            await asyncio.sleep(0.1)
            thinking.cancel()
            return thinking

        asyncio.run(run())
        self.assertEqual(asked, ["What is the capital?", "And of France?"], log)
        self.assertTrue(any(line.startswith("could not say part 1/2") for line in log), log)

    def test_a_failing_question_is_said_to_have_failed_and_the_next_is_answered(self):
        log = []
        transcripts = iter([RuntimeError("the model broke"), ("And of France?", "en")])

        def transcribe(pcm, language, detect=True):
            found = next(transcripts)
            if isinstance(found, Exception):
                raise found
            return found

        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, lambda text: "Paris.", transcribe,
                        lambda text, language: text.encode(), lambda: {})
        bot.speech = Recorder()
        bot.log = log.append

        original = bot.answer

        async def answer(utterance, ended, about=None):
            if about and about.get("boom"):
                raise RuntimeError("something else broke")
            return await original(utterance, ended, about)

        bot.answer = answer

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            await bot.utterances.put((b"", bot.clock(), {"boom": True}))
            await asyncio.sleep(0.2)
            await bot.utterances.put((b"", bot.clock(), {}))  # Whisper fails on it
            await asyncio.sleep(0.2)
            await bot.utterances.put((b"", bot.clock(), {}))
            await asyncio.sleep(0.3)
            thinking.cancel()

        asyncio.run(run())
        said = [pcm.decode() for pcm in bot.speech.said if not pcm.startswith(b"\x00") and pcm not in bot.cues.values()]
        self.assertEqual(said.count(call.saying("failed", "en").split(". ")[0] + "."), 2, log)  # each failure said
        self.assertEqual(said[-1], "Paris.", log)
        self.assertTrue(any(line.startswith("could not answer") for line in log), log)
        self.assertTrue(any(line.startswith("could not write down") for line in log), log)

    def test_the_bot_leaves_when_its_goodbye_cannot_be_said(self):
        bot = self.bot()

        async def say(*args, **options):
            raise RuntimeError("no voice")

        bot.say = say
        saved = call.MAX_MINUTES
        call.MAX_MINUTES = 0.5 / 60

        async def run():
            watching = asyncio.ensure_future(bot.watch())
            await asyncio.wait_for(bot.stopped.wait(), 5)
            watching.cancel()

        try:
            asyncio.run(run())
        finally:
            call.MAX_MINUTES = saved
        self.assertTrue(bot.stopped.is_set())

    def test_the_goodbye_is_heard_before_the_bot_leaves(self):
        bot = self.bot()
        bot.speak = lambda text, language: b"\x01\x00" * 960 * 50  # one second
        saved = call.MAX_MINUTES, call.BYE_GRACE
        call.MAX_MINUTES, call.BYE_GRACE = 0.5 / 60, 0.2

        async def run():
            watching = asyncio.ensure_future(bot.watch())

            async def pump():
                while not bot.stopped.is_set():
                    bot.speech.frame()
                    await asyncio.sleep(0.02)

            pumping = asyncio.ensure_future(pump())
            await asyncio.wait_for(bot.stopped.wait(), 5)
            left = bot.speech.unsaid()
            watching.cancel()
            pumping.cancel()
            return left

        try:
            self.assertLess(asyncio.run(run()), 0.1, "it waited for the goodbye's length")
        finally:
            call.MAX_MINUTES, call.BYE_GRACE = saved

    def test_a_question_heard_during_the_goodbye_is_not_asked(self):
        asked = []
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "en"}, asked.append,
                        lambda pcm, language, detect=True: ("What is the capital?", "en"), lambda text, language: b"", lambda: {})
        bot.log = lambda message: None
        bot.leaving = True
        asyncio.run(bot.answer(b"", bot.clock(), {}))
        self.assertEqual(asked, [])

    def test_a_short_request_for_a_language_changes_it(self):
        def heard(text, found, language="de"):
            bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": language}, lambda text: "Gut.",
                            lambda pcm, language, detect=True: (text, found), lambda text, language: b"", lambda: {})
            bot.log = lambda message: None
            asyncio.run(bot.answer(b"", bot.clock(), {}))
            return bot.language

        # (call, said, Whisper's language, the call's language after)
        rows = [
            ("de", "Okay, stop.", "en", "de"), ("de", "No.", "en", "de"), ("de", "Thank you.", "en", "de"),
            ("de", "Sorry, what?", "en", "de"), ("de", "Nicht auf Englisch!", "de", "de"), ("de", "Nicht auf Englisch!", "en", "de"),
            ("de", "Kein Englisch, bitte.", "de", "de"), ("en", "No German, please.", "en", "en"),
            ("pl", "Nie po angielsku!", "pl", "pl"), ("de", "Kannst du Englisch?", "de", "de"),
            ("de", "Kannst du Englisch", "de", "de"), ("de", "Sprichst du Polnisch?", "de", "de"), ("en", "Polish it.", "en", "en"),
            ("de", "English or German?", "en", "de"), ("de", "English and German.", "en", "de"), ("de", "Auf Englisch?", "de", "de"),
            ("de", "In English?…", "en", "de"), ("de", "Not in English.", "en", "de"),
            ("de", "In English, please.", "en", "en"), ("en", "Auf Deutsch, bitte.", "de", "de"), ("de", "Po polsku.", "pl", "pl"),
            ("de", "English, please.", "en", "en"), ("de", "Auf Englisch bitte", "de", "en"), ("en", "Deutsch, bitte", "en", "de"),
            ("de", "Englisch jetzt", "de", "en"), ("de", "Speak English", "en", "en"), ("de", "Speak English, please.", "en", "en"),
            ("de", "Switch to English", "en", "en"), ("en", "Sprich Deutsch!", "de", "de"), ("en", "Bitte Deutsch.", "de", "de"),
            ("en", "Przejdź na polski", "pl", "pl"), ("de", "Okay, English", "en", "en"), ("de", "No, in English!", "en", "en"),
            ("en", "Nie, po polsku!", "pl", "pl"), ("en", "Nein, Deutsch!", "de", "de"),
            # In the call's own language, with a request word before the name (R-4f).
            ("de", "Sprich Englisch", "de", "en"), ("de", "Bitte Englisch", "de", "en"), ("de", "Nein, Englisch!", "de", "en"),
            ("en", "Speak German", "en", "de"), ("en", "Switch to German", "en", "de"), ("pl", "Przejdź na angielski", "pl", "en"),
            ("pl", "Na angielski", "pl", "en"), ("de", "No. English!", "de", "en"), ("en", "Nie. Po polsku.", "en", "pl"),
            # A question's verb is no request; a negation before or after the name blocks it.
            ("de", "Sprichst du Englisch", "de", "de"), ("en", "Can you German", "en", "en"), ("en", "Do you German", "en", "en"),
            ("de", "Bitte nicht Englisch", "de", "de"), ("de", "Bitte kein Englisch", "en", "de"), ("de", "Kein Englisch, bitte.", "en", "de"),
            ("de", "Never in English", "en", "de"), ("en", "No German, please.", "de", "en"), ("en", "Deutsch nicht", "de", "en"),
            ("en", "Deutsch, nein", "de", "en"), ("de", "English, no thanks", "en", "de"), ("de", "English? No.", "en", "de"),
            # A statement in the named language switches (the person speaks it); in another, not.
            ("en", "Deutsch ist schwer", "de", "de"), ("de", "Englisch ist schwer", "de", "de"), ("en", "I like Polish food", "en", "en"),
            # Longer: a request at the start (C-14); anything else by Whisper's language.
            ("de", "Antworte bitte auf Englisch", "de", "en"), ("de", "Bitte antworte auf Englisch", "de", "en"),
            ("en", "Please answer in German", "en", "de"), ("en", "Odpowiadaj po polsku od teraz", "en", "pl"),
            ("de", "Sprechen Sie bitte Englisch", "de", "en"), ("de", "Antworte bitte nicht auf Englisch", "de", "de"),
            ("de", "Ich lerne auf Englisch", "de", "de"), ("de", "Kannst du auf Englisch antworten", "de", "de"),
            ("de", "Can you speak English with me", "en", "en"),
            ("de", "Antworte bitte ab jetzt immer auf Englisch", "de", "en"), ("de", "Rede bitte mit uns auf Englisch", "de", "en"),
            ("de", "Wechsle bitte jetzt auf Englisch", "de", "en"), ("de", "Antwortet bitte alle auf Englisch", "de", "en"),
            ("en", "Reply in German from now on", "en", "de"), ("en", "Respond in German from now on", "en", "de"),
            ("en", "Talk to me in German please", "en", "de"), ("en", "Continue in German from now on", "en", "de"),
            ("en", "Switch to German from now on", "en", "de"), ("pl", "Mów do nas po angielsku proszę", "pl", "en"),
            ("pl", "Przejdźmy teraz na angielski proszę", "pl", "en"), ("en", "Mówmy teraz po polsku proszę", "en", "pl"),
            ("de", "Odpowiedz mi po angielsku proszę", "de", "en"),
            ("de", "Antworte bitte auf Englisch, weil meine Oma heute zu Besuch kommt", "de", "de"),
            # A negation blocks only its own name: a contrast or a reason still asks (P-1).
            ("en", "Deutsch, nicht Englisch!", "de", "de"), ("de", "English, not German.", "en", "en"),
            ("en", "Polski, nie angielski", "pl", "pl"), ("de", "Sprich Englisch, nicht Deutsch.", "de", "en"),
            ("de", "Sprich Englisch, sie versteht kein Deutsch.", "de", "en"), ("en", "Answer in German, not English.", "en", "de"),
            ("pl", "Mów po angielsku, ona nie rozumie", "pl", "en"), ("pl", "Odpowiadaj po angielsku, nie po polsku", "pl", "en"),
            ("en", "Polsku nie umiem", "pl", "en"),
            # Words that ask only in their place: a statement stays (P-2).
            ("en", "We speak Polish.", "en", "en"), ("en", "I speak German.", "en", "en"), ("en", "Talk to German people.", "en", "en"),
            ("de", "Na Englisch natürlich.", "de", "de"), ("de", "Na Englisch halt", "de", "de"), ("pl", "Idę na angielski", "pl", "pl"),
            ("en", "Off to German", "en", "en"), ("en", "Welcome to Polish", "en", "en"),
            ("en", "Speak to German customers politely", "en", "en"), ("en", "Reply to Polish emails quickly", "en", "en"),
            ("de", "Bitte Englisch lernen", "de", "de"), ("en", "Twitch to German.", "en", "de"),
            # Corrections need "nein", "no" or "nie" and a mark; hesitation dots are none (C-20, C-21).
            ("de", "Nein Englisch", "de", "de"), ("de", "Nie wieder Englisch!", "de", "de"), ("de", "Bitte sprich Englisch", "de", "en"),
            ("en", "Please speak German", "en", "de"), ("de", "Okay, Englisch", "de", "de"), ("de", "Nein! Englisch!", "de", "en"),
            ("de", "Nicht... auf Englisch!", "de", "de"), ("de", "Kein... Englisch, bitte", "en", "de"),
            ("de", "Not... in English", "en", "de"), ("de", "Never... English", "en", "de"), ("en", "Nie... po polsku", "pl", "en"),
            ("de", "Nicht… auf Englisch!", "de", "de"), ("en", "German, not English", "en", "de"), ("de", "Englisch, nicht Deutsch", "de", "en"),
            # The long path agrees with the short one on "to"; words between a request verb and the name (P-3, P-4).
            ("en", "Twitch to German, please.", "en", "de"), ("en", "Switch to German, please.", "en", "de"),
            ("en", "Change to German, please.", "en", "de"), ("en", "Go back to German", "en", "de"), ("en", "Now back to German", "en", "de"),
            ("en", "Back to German", "en", "de"), ("en", "Change to German", "en", "de"), ("en", "Twitch to German streams", "en", "en"),
            ("en", "Back to German class", "en", "en"),
            ("de", "Sprich bitte Englisch, sie versteht kein Deutsch.", "de", "en"), ("de", "Sprich bitte Englisch mit ihr.", "de", "en"),
            ("de", "Sprich mal Englisch.", "de", "en"), ("de", "Sprich doch Englisch", "de", "en"), ("de", "Sprich bitte Englisch, Oma ist da", "de", "en"),
            ("de", "Bitte, sprich Englisch", "de", "en"), ("de", "Ich sprich mal Englisch", "de", "de"),
            # C-26 and C-27: more request forms; a negation starting another clause after a request does not block it.
            ("pl", "Zmień na angielski", "pl", "en"), ("pl", "Przełącz na angielski", "pl", "en"), ("pl", "Przełącz się na angielski", "pl", "en"),
            ("de", "Bitte Englisch, danke", "de", "en"), ("de", "Bitte Englisch sprechen", "de", "en"), ("de", "Bitte Englisch reden", "de", "en"),
            ("de", "Wechsel zu Englisch", "de", "en"), ("de", "Ich gehe zu Englisch", "de", "de"), ("de", "Nein.. Englisch", "de", "de"),
            ("de", "Sprich Englisch, nicht so schnell.", "de", "en"), ("de", "Antworte auf Englisch, nicht so lang", "de", "en"),
            ("pl", "Mów po angielsku, nie tak szybko", "pl", "en"), ("en", "Answer in German, no jokes", "en", "en"),
            ("de", "Auf Englisch, nein danke", "de", "de"), ("de", "Sprich Englisch nicht", "de", "de"),
            ("en", "Switch to German, no wait, English", "en", "en"),
            ("de", "Gehe zu Englisch", "de", "de"), ("en", "Deutsch, nicht gut", "de", "en"), ("de", "Sprich Englisch nicht so schnell", "de", "de"),
            ("de", "Antworte auf Englisch, nein danke", "de", "de"), ("de", "No.. English", "en", "de"),
        ]
        for language, text, found, after in rows:
            self.assertEqual(heard(text, found, language), after, (language, text, found))

    def test_the_language_rows(self):
        """Every row of language_rows.tsv (the reviews' probes, one row per utterance) keeps its
        result: a changed row is a regression, or a miss fixed (then its row is updated)."""
        def heard(text, found, language):
            bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": language}, lambda text: "Gut.",
                            lambda pcm, language, detect=True: (text, found), lambda text, language: b"", lambda: {})
            bot.log = lambda message: None
            asyncio.run(bot.answer(b"", bot.clock(), {}))
            return bot.language

        path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "language_rows.tsv")
        with open(path, encoding="utf-8") as table:
            rows = [line.rstrip("\n").split("\t") for line in table if line.strip() and not line.startswith("#")]
        # A lost row fails too: the count and hash tools/language_rows.py prints (update both with new rows).
        keys = sorted("\t".join(row[:3]) for row in rows)
        self.assertEqual((len(keys), hashlib.sha256("\n".join(keys).encode()).hexdigest()[:16]), (649, "4a671b68f2c87896"))
        now = [(language, text, found, after, heard(text, found, language), why) for language, text, found, after, why, _ in rows]
        changed = [row for row in now if row[3] != row[4]]
        self.assertEqual(changed, [], "(call, said, Whisper's language, the row's result, now, why)")

    def test_think_stops_its_question_when_cancelled(self):
        bot = self.bot()
        cancelled = []

        async def answer(utterance, ended, about=None):
            try:
                await asyncio.sleep(10)
            except asyncio.CancelledError:
                cancelled.append(True)
                raise

        bot.answer = answer

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            await bot.utterances.put((b"", bot.clock(), {}))
            await asyncio.sleep(0.1)
            thinking.cancel()
            await asyncio.sleep(0.1)
            return list(cancelled)  # before the loop's end cancels what is left

        self.assertEqual(asyncio.run(run()), [True])

    def test_a_failing_greeting_ends_the_calls_tasks(self):
        bot = self.bot()

        class Line:
            def __init__(self):
                self.sent = []

            async def send(self, message):
                self.sent.append(message)

            async def recv(self):
                if not self.sent or "hello" in self.sent[-1] and not getattr(self, "greeted", False):
                    self.greeted = True
                    return json.dumps({"type": "hello", "hello": {"sessionid": "bot1"}})
                await asyncio.sleep(3600)

        line = Line()

        async def connect(url, max_size=None):
            return line

        async def publish():
            pass

        async def say(*args, **options):
            raise RuntimeError("no voice")

        bot.connect, bot.publish, bot.say = connect, publish, say
        bot.settings = lambda: {"server": "wss://signal.example"}

        async def run():
            with self.assertRaises(RuntimeError):
                await bot._run()  # pylint: disable=protected-access
            await asyncio.sleep(0)
            return [task for task in asyncio.all_tasks() if task is not asyncio.current_task()]

        self.assertEqual(asyncio.run(run()), [])

    def answered(self, first, again, during=True):
        """What is asked for a judged question written down first as first, then as again."""
        asked = []
        passes = iter([again])
        bot = call.Call("abcdef12", {"secret": "s", "backend": "b", "language": "de"},
                        lambda text: asked.append(text) or "Gut.", lambda pcm, language, detect=True: (next(passes), "en"),
                        lambda text, language: text.encode(), lambda: {})
        log = []
        bot.log = log.append

        async def run():
            return await bot.answer(b"", time.monotonic(), {"during": during, "judged": True, "first": (first, "de")})

        asyncio.run(run())
        return asked, log

    def test_a_judged_question_is_asked_as_written_down_again(self):
        self.assertEqual(self.answered("Wat time is it?", "What time is it?")[0], ["What time is it?"], "its language found")
        self.assertEqual(self.answered("Okay, stopp.", "Okay.")[0], ["Okay."], "judged a question once: not judged again")

    def test_a_judged_question_written_down_as_nothing_keeps_the_first_text(self):
        asked, log = self.answered("Stop, what about Bonn?", "Untertitel im Auftrag des ZDF")
        self.assertEqual(asked, ["Stop, what about Bonn?"])
        self.assertTrue(any(line.startswith("written down again: nothing") for line in log), log)
        self.assertEqual(self.answered("", "")[0], [], "nothing either time: nothing asked")

    def test_learning_waits_while_the_bot_is_held(self):
        bot = self.bot()
        bot.speech.say(voice_like(2.0, 3), 0)
        hearing = call.Hearing(bot, "anna5678", lambda frame: False)
        bot.speech.frame()
        bot.speech.pause("ben#1")
        for _ in range(40):
            hearing.voiced(b"\x01\x00" * 480)
        self.assertEqual(len(hearing.echo), 0, "nothing comes back of a held bot")
        bot.speech.resume("ben#1")
        bot.speech.frame()
        for _ in range(40):
            hearing.voiced(b"\x01\x00" * 480)
        self.assertGreater(len(hearing.echo), 0)

    def test_the_line_is_over_the_loudest_tenth_and_the_median(self):
        hearing = call.Hearing(self.bot(), "anna5678", lambda frame: False)
        later = hearing.call.speech.part_started + 10
        hearing.echo.extend([10 ** (-60 / 20)] * 80 + [10 ** (-25 / 20)] * 20)  # with good echo cancellation, now and then a leak
        self.assertAlmostEqual(hearing.line(later), 19, places=0)  # 6 dB over the leaks, not 12 over the median
        hearing.echo.clear()
        hearing.echo.extend([10 ** (-30 / 20)] * 100)  # steady echo
        self.assertAlmostEqual(hearing.line(later), 18, places=0)  # 12 dB over the median

    @unittest.skipUnless(importlib.util.find_spec("webrtcvad") and importlib.util.find_spec("av"), "needs webrtcvad and PyAV")
    def test_a_person_who_leaves_has_their_hearing_closed(self):
        closed = []

        class Recorded(call.Hearing):
            def close(self):
                closed.append(self.session)
                super().close()

        class Gone:
            async def recv(self):
                raise RuntimeError("the track ended")

        bot = self.bot()
        saved = call.Hearing
        call.Hearing = Recorded
        try:
            asyncio.run(bot.listen("anna5678", Gone()))
        finally:
            call.Hearing = saved
        self.assertEqual(closed, ["anna5678"])

    def test_closing_a_hearing_logs_the_short_sounds_not_yet_logged(self):
        bot = self.bot()
        log = []
        bot.log = log.append
        hearing = call.Hearing(bot, "anna5678", lambda frame: True)
        hearing.noise = (bot.clock(), 2)
        hearing.close()
        self.assertEqual(log, ["2 short sound(s) from anna56: no question"])

    def test_think_stops_its_saying_when_waiting_fails(self):
        bot = self.bot()
        bot.log = lambda message: None
        cancelled = []

        async def answer(utterance, ended, about=None):
            return "Berlin.", "en", ""

        async def say(text, language, **options):
            try:
                await asyncio.sleep(10)
            except asyncio.CancelledError:
                cancelled.append(text)
                raise

        async def wait_for(work, ended, heard=False):
            if heard:
                await asyncio.sleep(0.05)  # the answer is being said
                raise RuntimeError("the waiting broke")
            await work

        bot.answer, bot.say, bot.wait_for = answer, say, wait_for

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            await bot.utterances.put((b"", bot.clock(), {}))
            await asyncio.sleep(0.2)
            done = list(cancelled)
            thinking.cancel()
            return done

        self.assertEqual(asyncio.run(run()), ["Berlin."])

    def test_the_logged_echo_stops_at_the_guards_limit(self):
        bot = self.bot()
        log = []
        bot.log = log.append
        hearing = call.Hearing(bot, "anna5678", lambda frame: False)
        hearing.echo.extend([0.0] * call.ECHO_LEARN)  # nothing came back: digital silence
        bot.hearings["anna5678"] = hearing

        async def run():
            await bot.report(bot.speech.generation, bot.speech.answers)

        asyncio.run(run())
        self.assertIn("anna56 40/40 dB", log[0])

    def test_think_stops_its_question_when_waiting_fails(self):
        bot = self.bot()
        bot.log = lambda message: None
        cancelled = []

        async def answer(utterance, ended, about=None):
            try:
                await asyncio.sleep(10)
            except asyncio.CancelledError:
                cancelled.append(True)
                raise

        async def wait_for(work, ended, heard=False):
            await asyncio.sleep(0.05)  # the question is being answered
            raise RuntimeError("the waiting broke")

        bot.answer, bot.wait_for = answer, wait_for

        async def run():
            thinking = asyncio.ensure_future(bot.think())
            await bot.utterances.put((b"", bot.clock(), {}))
            await asyncio.sleep(0.2)
            done = list(cancelled)
            thinking.cancel()
            return done

        self.assertEqual(asyncio.run(run()), [True])

    @unittest.skipUnless(importlib.util.find_spec("webrtcvad") and importlib.util.find_spec("av"), "needs webrtcvad and PyAV")
    def test_a_person_who_left_is_no_longer_reported(self):
        class Gone:
            async def recv(self):
                raise RuntimeError("the track ended")

        bot = self.bot()

        async def run():
            await bot.listen("anna5678", Gone())

        asyncio.run(run())
        self.assertEqual(bot.hearings, {})

    def test_thanks_after_an_answer_is_answered(self):
        async def run():
            return await self.bot().answer(b"", time.monotonic(), {"during": False})

        self.assertEqual(asyncio.run(run())[0], "You are welcome.")

    def test_barge_in_ms_is_capped_below_the_hold(self):
        import importlib  # pylint: disable=import-outside-toplevel

        os.environ.update(CALL_BARGE_IN_MS="5000", CALL_PULSE_SECONDS="0", CALL_MAX_MINUTES="0", CALL_ALONE_SECONDS="0",
                          CALL_MAX_ACTIVE="inf")
        try:
            importlib.reload(call)
            self.assertEqual((call.PULSE_SECONDS, call.MAX_MINUTES), (0.5, 1), "no busy loop of ticks; not over at once")
            self.assertEqual((call.ALONE_SECONDS, call.MAX_ACTIVE), (5, 2), "not gone at once; no infinity")
            self.assertEqual(call.BARGE_IN_MS, call.MAX_BARGE_IN_MS)
            self.assertLess(call.BARGE_IN_MS / 1000, call.HOLD_SECONDS)
            segmenter = call.Segmenter(lambda frame: True)
            self.assertEqual((segmenter.confirm, segmenter.run.maxlen), (40, 46))
        finally:
            for name in ("CALL_BARGE_IN_MS", "CALL_PULSE_SECONDS", "CALL_MAX_MINUTES", "CALL_ALONE_SECONDS", "CALL_MAX_ACTIVE"):
                del os.environ[name]
            importlib.reload(call)


class EndToEndVerdictTest(unittest.TestCase):
    """call_e2e.py's verdict: a misspelt last word passes, a cut answer fails."""

    QUESTION = ["Was ist die Hauptstadt von Deutschland?"]
    HEARD = ("Hallo Anna, hier ist Claud. Was kann ich für dich tun? Moment. Die Hauptstadt von Deutschland ist Berlin. "
             "Sie liegt im Nordosten des Landes an der Spree. Seit 1990 ist sie wieder die Hauptstadt des ganzen Landes. "
             "Dort sitzen der Bundestag und die Regierung. Am bekanntesten ist wohl das %s Tor.")

    def setUp(self):
        import call_e2e  # pylint: disable=import-outside-toplevel

        self.e2e = call_e2e
        self.parts = len(call.sentences(call.spoken(call_e2e.ANSWER)))

    def said(self, n):
        return ["heard 39 characters (de)", "said %d/%d parts, gaps 0.0 s, late up to 0 ms, 0 frames taken for its echo" % (n, self.parts)]

    def test_a_misspelt_last_word_passes(self):
        for word in ("Brandenburger", "Bramdenbogator", "Brandenburga"):
            self.assertEqual(self.e2e.verdict(self.QUESTION, self.HEARD % word, self.said(self.parts)), "", word)
        credit = " Untertitel im Auftrag des ZDF für funk, 2017."
        self.assertEqual(self.e2e.verdict(self.QUESTION, self.HEARD % "Bramdenbogator" + credit, self.said(self.parts)), "",
                         "a credit Whisper adds to the silence after it")

    def test_the_last_sentence_is_found_however_whisper_spells_it(self):
        heard = self.HEARD % "Brandenburger"
        for spelt in ("An bekanntesten ist", "Am bekanntesten ist", "Am bekanntestenist", "Am bekanntisten ist"):
            self.assertEqual(self.e2e.verdict(self.QUESTION, heard.replace("Am bekanntesten ist", spelt), self.said(self.parts)), "",
                             spelt)
        without = heard.replace("Am bekanntesten ist wohl", "Und")  # no anchor: the last words count
        self.assertEqual(self.e2e.verdict(self.QUESTION, without, self.said(self.parts)), "")
        cut = heard.split(" Am bekanntesten")[0]  # cut before the last sentence: no anchor, no last word
        self.assertEqual(self.e2e.verdict(self.QUESTION, cut, self.said(self.parts)), "the caller did not hear the answer's last words")

    def test_a_cut_answer_fails(self):
        cut = self.HEARD.split(" Am bekanntesten")[0]
        self.assertEqual(self.e2e.verdict(self.QUESTION, cut, self.said(self.parts)), "the caller did not hear the answer's last words")
        cut = (self.HEARD % "").split(" Am bekanntesten")[0].replace(" Berlin.", ".")
        self.assertEqual(self.e2e.verdict(self.QUESTION, cut, self.said(self.parts)), "the caller did not hear the whole answer")
        self.assertEqual(self.e2e.verdict(self.QUESTION, self.HEARD % "Brandenburger", self.said(self.parts - 1)),
                         "the bot did not say every part of the answer")
        self.assertEqual(self.e2e.verdict(self.QUESTION, self.HEARD % "Brandenburger", ["stopped speaking: …"] + self.said(self.parts)),
                         "the bot stopped speaking")
        self.assertEqual(self.e2e.verdict(self.QUESTION, self.HEARD % "Tisch", self.said(self.parts)),
                         "the caller did not hear the answer's last words")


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
