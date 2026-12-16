"""不发真实请求：替换 urllib.request.urlopen 后原样执行文章里的 summary.py。"""
import contextlib
import io
import json
import os
import pathlib
import runpy
import unittest
import urllib.request
from unittest import mock

SCRIPT = str(pathlib.Path(__file__).with_name("summary.py"))
ENV = {"OPENAI_API_KEY": "test-key", "OPENAI_MODEL": "test-model"}


def run_with(response: dict):
    sent = {}

    def fake_urlopen(request, timeout=None):
        sent.update(url=request.full_url, headers=dict(request.header_items()),
                    body=json.loads(request.data), timeout=timeout)
        return contextlib.closing(io.BytesIO(json.dumps(response).encode()))

    out = io.StringIO()
    with mock.patch.dict(os.environ, ENV), mock.patch.object(urllib.request, "urlopen", fake_urlopen), \
            contextlib.redirect_stdout(out):
        runpy.run_path(SCRIPT, run_name="__main__")
    return out.getvalue(), sent


def message(*parts):
    return {"status": "completed", "output": [{"type": "reasoning"}, {"type": "message", "content": list(parts)}]}


class SummaryScriptTest(unittest.TestCase):
    def test_prints_joined_text_and_sends_expected_request(self):
        out, sent = run_with(message({"type": "output_text", "text": "要点一。"}, {"type": "output_text", "text": "要点二。"}))

        self.assertEqual(out, "要点一。要点二。\n")
        self.assertEqual(sent["url"], "https://api.openai.com/v1/responses")
        self.assertEqual(sent["headers"]["Authorization"], "Bearer test-key")
        self.assertEqual(sent["body"]["model"], "test-model")
        self.assertIs(sent["body"]["store"], False)
        self.assertEqual(sent["timeout"], 90)

    def test_incomplete_refusal_and_empty_text_raise(self):
        cases = {
            "响应未完成": {"status": "incomplete", "output": []},
            "模型拒绝了本次请求": message({"type": "refusal", "refusal": "无法协助"}),
            "没有可展示文本": message({"type": "output_text", "text": " \n"}),
        }
        for expected, response in cases.items():
            with self.subTest(expected), self.assertRaisesRegex(RuntimeError, expected):
                run_with(response)


if __name__ == "__main__":
    unittest.main()
