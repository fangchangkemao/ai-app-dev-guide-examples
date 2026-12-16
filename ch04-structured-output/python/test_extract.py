import json
import unittest

import extract as ex

POST = "升级到 Laravel 13.2 后，Docker 里执行 php artisan migrate 报 SQLSTATE[HY000] [2002] Connection refused。本机直接跑没问题。"
VALID = {
    "category": "database",
    "framework_version": "Laravel 13.2",
    "environment": "Docker",
    "error_text": "SQLSTATE[HY000] [2002] Connection refused",
    "repro_steps": ["在 Docker 里执行 php artisan migrate"],
    "needs_more_info": False,
}


def completed(text: str) -> dict:
    return {"status": "completed", "output": [{"type": "message", "content": [{"type": "output_text", "text": text}]}]}


class ExtractTest(unittest.TestCase):
    def test_returns_checked_object_and_requests_strict_schema(self):
        sent = []

        def send(payload):
            sent.append(payload)
            return completed(json.dumps(VALID, ensure_ascii=False))

        self.assertEqual(ex.extract(POST, model="test-model", send=send), VALID)
        fmt = sent[0]["text"]["format"]
        self.assertEqual((fmt["type"], fmt["name"], fmt["strict"]), ("json_schema", "install_issue", True))
        self.assertIs(fmt["schema"]["additionalProperties"], False)
        self.assertIs(sent[0]["store"], False)

    def test_format_errors(self):
        cases = {
            "不是合法 JSON": '好的：{"category":"database"}',
            "缺少字段 environment": json.dumps({k: v for k, v in VALID.items() if k != "environment"}),
            "多余字段 confidence": json.dumps(VALID | {"confidence": 0.9}),
            "category 不在允许值内": json.dumps(VALID | {"category": "network"}),
            "needs_more_info 必须是布尔值": json.dumps(VALID | {"needs_more_info": "false"}),
        }
        for message, text in cases.items():
            with self.subTest(message), self.assertRaises(ex.StructuredOutputError) as caught:
                ex.extract(POST, model="m", send=lambda _: completed(text))
            self.assertEqual(caught.exception.reason, "format")
            self.assertIn(message, caught.exception.errors)

    def test_well_formed_but_fabricated_content_is_a_business_error(self):
        fabricated = VALID | {"error_text": "Access denied for user root"}
        with self.assertRaises(ex.StructuredOutputError) as caught:
            ex.extract(POST, model="m", send=lambda _: completed(json.dumps(fabricated)))
        self.assertEqual((caught.exception.reason, caught.exception.errors), ("business", ["error_text 不是原文中的文字"]))

        self.assertEqual(ex.business_errors(VALID | {"environment": None}, POST), ["关键信息缺失时 needs_more_info 必须为 true"])
        self.assertEqual(ex.business_errors(VALID | {"environment": None, "needs_more_info": True}, POST), [])

    def test_empty_strings_count_as_missing(self):
        empty = VALID | {"framework_version": "", "environment": "  ", "error_text": ""}
        self.assertEqual(ex.business_errors(empty, POST), ["关键信息缺失时 needs_more_info 必须为 true"])
        self.assertEqual(ex.business_errors(empty | {"needs_more_info": True}, POST), [])

    def test_refusal_and_truncation_are_not_parsed(self):
        refusal = {"status": "completed", "output": [{"type": "message", "content": [{"type": "refusal", "refusal": "无法协助"}]}]}
        truncated = {"status": "incomplete", "output": [{"type": "message", "content": [{"type": "output_text", "text": '{"cat'}]}]}
        with self.assertRaisesRegex(RuntimeError, "拒绝"):
            ex.extract(POST, model="m", send=lambda _: refusal)
        with self.assertRaisesRegex(RuntimeError, "未完成"):
            ex.extract(POST, model="m", send=lambda _: truncated)


if __name__ == "__main__":
    unittest.main()
