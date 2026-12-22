"""Check an exported DemoBox tutorial without contacting the application.

Usage: python atlas-assets.py DIRECTORY [--steps N] [--pages N] [--slides N] [--questions N]
Requires PyMuPDF, FFmpeg and FFprobe. The playback input is the locally remuxed HLS stream.
"""
import argparse
import json
import subprocess
from pathlib import Path

import fitz


def check_media(path, expected_audio):
    data = json.loads(subprocess.check_output([
        "ffprobe", "-v", "error", "-show_streams", "-show_format", "-of", "json", str(path)
    ]))
    streams = data["streams"]
    video = [s for s in streams if s["codec_type"] == "video"]
    assert len(video) == 1, path
    assert sum(s["codec_type"] == "audio" for s in streams) == expected_audio, path
    duration = float(data["format"].get("duration", "0"))
    assert duration > 0, path
    subprocess.run(["ffmpeg", "-v", "error", "-xerror", "-i", str(path), "-f", "null", "-"],
                   check=True, timeout=180)
    print(path.name, video[0]["width"], video[0]["height"], round(duration, 3), "s",
          expected_audio, "audio")
    return duration


def check_pdf(path, expected_count, landscape):
    with fitz.open(path) as doc:
        if expected_count:
            assert len(doc) == expected_count, (path, len(doc))
        for page in doc:
            assert bool(page.rect.width > page.rect.height) == landscape, path
            words = page.get_text("words")
            assert words, (path, page.number, "blank")
            outside = [w[4] for w in words if not (page.rect + (-2, -2, 2, 2)).contains(fitz.Rect(w[:4]))]
            assert not outside, (path, page.number, outside)
            if expected_count == 1:
                assert page.get_images(), (path, "missing visual")
                for line in page.get_text().splitlines():
                    assert line.strip() not in {'?', '!', ':', ';', '»', '«'}, (path, 'orphan punctuation', line)
        print(path.name, len(doc), "pages", sum(len(p.get_text("words")) for p in doc), "words")


def check_export(folder, steps=None, pages=None, slides=None, questions=None):
    def one(pattern):
        files = list(folder.glob(pattern))
        assert len(files) == 1, (pattern, len(files))
        return files[0]

    check_pdf(one("*-guide.pdf"), pages, False)
    check_pdf(one("*-slides.pdf"), slides, True)
    check_media(one("*-lecture.mp4"), 1)
    clips = sorted(folder.glob("*_clip_*.mp4"))
    stills = sorted(folder.glob("*_step_*.png"))
    assert len(clips) == len(stills) > 0
    if steps:
        assert len(stills) == steps, (len(stills), steps)
    for clip, still in zip(clips, stills):
        check_media(clip, 0)
        pix = fitz.Pixmap(str(still))
        assert min(pix.width, pix.height) > 0 and not pix.is_unicolor, still
    quiz = json.loads(one("*-quiz.json").read_text(encoding="utf-8"))["questions"]
    if questions:
        assert len(quiz) == questions, len(quiz)
    prompts = set()
    for q in quiz:
        prompt = q["prompt"].strip().casefold()
        assert prompt and prompt not in prompts
        prompts.add(prompt)
        answers = q["answers"]
        assert answers
        if q["type"] == "true_false":
            assert len(answers) == 1 and isinstance(answers[0], bool)
        else:
            choices = q["choices"]
            assert len(choices) >= 2 and all(item.strip() for item in choices)
            assert all(type(idx) is int and 0 <= idx < len(choices) for idx in answers)
            if q["type"] == "single":
                assert len(answers) == 1
    print(len(stills), "steps", len(quiz), "questions")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("folder", type=Path)
    for option in ["steps", "pages", "slides", "questions"]:
        parser.add_argument("--" + option, type=int)
    check_export(**vars(parser.parse_args()))
