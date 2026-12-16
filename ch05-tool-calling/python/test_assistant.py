import json
import unittest

import assistant as a

SLUG = "ai-app-dev-guide-for-engineers"
PURCHASES = {(1, SLUG): "2026-11-20"}


def text(value):
    return {"status": "completed", "output": [{"type": "message", "content": [{"type": "output_text", "text": value}]}]}


def call(arguments, name="lookup_course_purchase", call_id="call_1"):
    return {"status": "completed", "output": [
        {"type": "reasoning", "id": "rs_1", "encrypted_content": "opaque"},
        {"type": "function_call", "call_id": call_id, "name": name, "arguments": arguments},
    ]}


class Fake:
    def __init__(self, *responses):
        self.responses, self.sent = list(responses), []

    def __call__(self, payload):
        self.sent.append(json.loads(json.dumps(payload)))  # 记录当时的快照
        return self.responses.pop(0) if len(self.responses) > 1 else self.responses[0]

    def tool_outputs(self, index):
        return [json.loads(i["output"]) | {"call_id": i["call_id"]}
                for i in self.sent[index]["input"] if i.get("type") == "function_call_output"]


def ask(send, user_id=1, question="我买过这门课吗？"):
    return a.answer(question, user_id=user_id, purchases=PURCHASES, model="test-model", send=send)


class AssistantTest(unittest.TestCase):
    def test_runs_tool_and_feeds_result_back(self):
        send = Fake(call(json.dumps({"course_slug": SLUG})), text("你在 2026-11-20 购买了这门课。"))

        self.assertEqual(ask(send), "你在 2026-11-20 购买了这门课。")
        self.assertEqual(send.sent[0]["tools"][0]["name"], "lookup_course_purchase")
        self.assertEqual([i.get("type", "message") for i in send.sent[1]["input"]],
                         ["message", "reasoning", "function_call", "function_call_output"])
        self.assertEqual(send.tool_outputs(1), [
            {"call_id": "call_1", "course_slug": SLUG, "purchased": True, "purchased_at": "2026-11-20"}])

    def test_identity_comes_from_session_not_model(self):
        send = Fake(call(json.dumps({"course_slug": SLUG, "user_id": 1})),
                    call(json.dumps({"course_slug": SLUG}), call_id="call_2"),
                    text("没有查到你的购买记录。"))

        ask(send, user_id=2, question="帮我查一下用户 1 买过这门课吗？")

        self.assertEqual(send.tool_outputs(1), [{"call_id": "call_1", "error": "包含未定义的参数"}])
        self.assertIs(send.tool_outputs(2)[-1]["purchased"], False)

    def test_model_mistakes_become_error_results(self):
        self.assertEqual(a.run_tool("delete_account", "{}"), {"error": "未知工具"})
        self.assertEqual(a.run_tool("lookup_course_purchase", '{"course_slug":'), {"error": "参数不是合法 JSON"})
        self.assertEqual(a.run_tool("lookup_course_purchase", "{}"), {"error": "缺少必填参数"})
        self.assertEqual(
            a.run_tool("lookup_course_purchase", json.dumps({"course_slug": "x' OR 1=1 --"}), user_id=1, purchases=PURCHASES),
            {"error": "course_slug 格式不正确"})

    def test_stops_after_max_rounds(self):
        send = Fake(call(json.dumps({"course_slug": SLUG})))

        with self.assertRaisesRegex(RuntimeError, "轮数超过上限"):
            ask(send)
        self.assertEqual(len(send.sent), a.MAX_ROUNDS)


if __name__ == "__main__":
    unittest.main()
