import json
import pathlib
import unittest

import agent

TRAJECTORIES = sorted(pathlib.Path(__file__).parent.parent.joinpath("trajectories").glob("*.json"))


class Recorded:
    """按顺序放出录好的响应；用完了还来要，说明循环多问了一次模型。"""

    def __init__(self, responses):
        self.responses, self.sent = list(responses), []

    def __call__(self, payload):
        self.sent.append(json.loads(json.dumps(payload)))
        return self.responses.pop(0)  # 用完时抛 IndexError


def env_for(t: dict, send) -> dict:
    return {"send": send, "model": "test-model", "max_steps": t["limits"]["max_steps"],
            "max_cost_usd": t["limits"]["max_cost_usd"], "prices": t["price_per_million"],
            "purchases": t["purchases"], "refunds": [], "today": t["today"]}


def load(name: str) -> dict:
    return json.loads(next(p for p in TRAJECTORIES if p.stem == name).read_text(encoding="utf-8"))


class AgentTest(unittest.TestCase):
    def test_replays_every_recorded_trajectory(self):
        self.assertEqual(len(TRAJECTORIES), 6)
        for path in TRAJECTORIES:
            with self.subTest(trajectory=path.stem):
                t = json.loads(path.read_text(encoding="utf-8"))
                send = Recorded(t["responses"])
                env = env_for(t, send)

                run = agent.advance(agent.new_run(t["message"], t["user_id"]), env)
                for approved in t["confirmations"]:
                    self.assertEqual(run["status"], "waiting_confirmation")
                    agent.advance(agent.confirm(run, approved, env), env)

                self.assertEqual({"status": run["status"], "stop_reason": run["stop_reason"],
                                  "model_calls": run["model_calls"], "refund_requests": len(env["refunds"]),
                                  "answer": run["answer"], "events": run["events"]}, t["expect"])
                self.assertEqual(send.responses, [])  # 录好的响应正好用完

    def test_side_effects_wait_for_a_person(self):
        t = load("refund-approved")
        env = env_for(t, Recorded(t["responses"]))

        run = agent.advance(agent.new_run(t["message"], 1), env)

        self.assertEqual(run["status"], "waiting_confirmation")
        self.assertEqual(run["pending_call"]["summary"], "为课程 ai-app-dev-guide-for-engineers 提交退款申请，原因：买重了")
        self.assertEqual(env["refunds"], [])

    def test_state_survives_serialization_and_resumes_in_another_process(self):
        t = load("refund-approved")
        send = Recorded(t["responses"])
        env = env_for(t, send)
        saved = json.dumps(agent.advance(agent.new_run(t["message"], 1), env), ensure_ascii=False)

        # 「另一个进程」：只拿到保存的字符串
        run = json.loads(saved)
        agent.advance(agent.confirm(run, True, env), env)

        self.assertEqual(run["status"], "completed")
        self.assertEqual(len(send.sent), 3)  # 没有从头再来
        self.assertEqual(len(env["refunds"]), 1)

    def test_a_failed_model_call_is_retried_from_the_saved_state(self):
        t = load("refund-approved")
        responses = iter([t["responses"][0], TimeoutError("上游超时"), t["responses"][2]])
        sent = []

        def send(payload):
            sent.append(json.loads(json.dumps(payload)))
            item = next(responses)
            if isinstance(item, Exception):
                raise item
            return item

        env = env_for(t, send)
        run = agent.new_run("我买过这门课吗？", 1)
        with self.assertRaises(TimeoutError):
            agent.advance(run, env)
        agent.advance(run, env)

        self.assertEqual(run["status"], "completed")
        self.assertEqual(run["events"], ["model", "tool:lookup_course_purchase", "model"])
        self.assertEqual([i["call_id"] for i in sent[2]["input"] if i.get("type") == "function_call_output"], ["call_1"])

    def test_stops_when_usage_is_unknown(self):
        t = load("stop-max-steps")
        response = dict(t["responses"][0], usage=None)

        run = agent.advance(agent.new_run(t["message"], 1), env_for(t, Recorded([response])))

        self.assertEqual((run["status"], run["stop_reason"]), ("stopped", "cost_unknown"))

    def test_the_tool_checks_again_at_execution_time(self):
        t = load("refund-approved")
        env = env_for(t, Recorded(t["responses"]))
        run = agent.advance(agent.new_run(t["message"], 1), env)
        env["refunds"].append({"user_id": 1, "course_slug": "ai-app-dev-guide-for-engineers", "reason": "别处提交", "status": "pending_review"})

        agent.confirm(run, True, env)

        self.assertEqual(len(env["refunds"]), 1)
        self.assertEqual(json.loads(run["input"][-1]["output"]), {"error": "这门课程已经有退款申请"})

    def test_model_mistakes_become_error_results(self):
        self.assertEqual(agent.parse_call("delete_account", "{}"), {"error": "未知工具"})
        self.assertEqual(agent.parse_call("create_refund_request", '{"course_slug":'), {"error": "参数不是合法 JSON"})
        self.assertEqual(agent.parse_call("create_refund_request", json.dumps({"course_slug": "a", "reason": "b", "user_id": 9})),
                         {"error": "包含未定义的参数"})

    def test_confirming_without_a_pending_call_is_refused(self):
        with self.assertRaisesRegex(RuntimeError, "没有等待确认"):
            agent.confirm(agent.new_run("你好", 1), True, {})


if __name__ == "__main__":
    unittest.main()
