#!/usr/bin/env python3
"""Fallback order for YouTube quality selection. No network and no yt-dlp required."""
from __future__ import annotations

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "worker"))

from rmm_worker import format_quality, pick_video_format  # noqa: E402


def video(fid: str, quality: int, *, width=None, height=None, note=None, vcodec="avc1", ext="mp4"):
    if width is None or height is None:
        height = quality
        width = int(quality * 16 / 9)
    return {
        "format_id": fid,
        "vcodec": vcodec,
        "acodec": "none",
        "ext": ext,
        "width": width,
        "height": height,
        "format_note": note if note is not None else f"{quality}p",
        "fps": 30,
        "tbr": quality,
    }


class FormatQualityTest(unittest.TestCase):
    def test_landscape_1080p(self):
        self.assertEqual(format_quality(video("137", 1080, width=1920, height=1080)), 1080)

    def test_vertical_short_1080p_uses_short_side(self):
        short = video("short", 1080, width=1080, height=1920, note="1080p")
        self.assertEqual(format_quality(short), 1080)

    def test_vertical_short_without_note_still_1080p(self):
        short = video("short", 1080, width=1080, height=1920, note="")
        self.assertEqual(format_quality(short), 1080)


class PickVideoFormatTest(unittest.TestCase):
    def test_first_preference_wins_when_available(self):
        formats = [video("1080", 1080), video("720", 720), video("480", 480)]
        picked = pick_video_format(formats, [1080, 720, 480])
        self.assertEqual(picked["quality"], 1080)
        self.assertEqual(picked["reason"], "exact")
        self.assertEqual(picked["format"]["format_id"], "1080")

    def test_second_preference_is_used_when_first_is_missing(self):
        formats = [video("720", 720), video("360", 360)]
        picked = pick_video_format(formats, [1080, 720, 480])
        self.assertEqual(picked["quality"], 720)
        self.assertEqual(picked["reason"], "exact")

    def test_does_not_skip_later_preference_for_an_in_between_quality(self):
        formats = [video("720", 720), video("480", 480), video("360", 360)]
        picked = pick_video_format(formats, [1080, 360])
        self.assertEqual(picked["quality"], 360)
        self.assertEqual(picked["reason"], "exact")

    def test_third_preference_is_used_when_first_two_are_missing(self):
        formats = [video("480", 480), video("240", 240)]
        picked = pick_video_format(formats, [1080, 720, 480])
        self.assertEqual(picked["quality"], 480)
        self.assertEqual(picked["reason"], "exact")

    def test_missing_preferences_prefer_closest_lower_quality(self):
        formats = [video("240", 240), video("144", 144), video("720", 720)]
        picked = pick_video_format(formats, [360])
        self.assertEqual(picked["quality"], 240)
        self.assertEqual(picked["reason"], "lower")

    def test_missing_preferences_use_closest_higher_when_nothing_lower_exists(self):
        formats = [video("720", 720), video("1080", 1080)]
        picked = pick_video_format(formats, [360])
        self.assertEqual(picked["quality"], 720)
        self.assertEqual(picked["reason"], "higher")

    def test_short_1080_matches_1080_preference(self):
        formats = [
            video("short1080", 1080, width=1080, height=1920, note="1080p"),
            video("short720", 720, width=720, height=1280, note="720p"),
        ]
        picked = pick_video_format(formats, [1080, 720])
        self.assertEqual(picked["quality"], 1080)
        self.assertEqual(picked["format"]["format_id"], "short1080")


if __name__ == "__main__":
    unittest.main()
