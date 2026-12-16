import json
import pathlib
import unittest

import rag

ROOT = pathlib.Path(__file__).parent.parent
QUESTION = "购买后多少天内可以申请退款"
# 固定向量：三个维度分别代表「退款」「安装」「版主事务」
VECTORS = {"退款审核": [0.9, 0.0, 0.4], "退款": [1.0, 0.0, 0.0], "环境要求": [0.0, 1.0, 0.0], "违规帖处理": [0.0, 0.1, 1.0]}


def embed(texts):
    """假的 Embeddings：按文本里出现的小节名返回固定向量。"""
    return [next((vector for key, vector in VECTORS.items() if key in text), [0.0, 0.0, 0.0]) for text in texts]


def knowledge_base():
    chunks = []
    for path in sorted(ROOT.joinpath("docs").glob("*.md")):
        chunks += rag.index_document(path.name, path.read_text(encoding="utf-8"), embed=embed)
    return chunks


def model_says(answer, sent):
    def send(payload):
        sent.append(payload)
        text = answer if isinstance(answer, str) else json.dumps(answer, ensure_ascii=False)
        return {"status": "completed", "output": [{"type": "message", "content": [{"type": "output_text", "text": text}]}]}
    return send


class RagTest(unittest.TestCase):
    def test_chunker_matches_the_fixture_shared_with_php_and_node(self):
        expected = json.loads(ROOT.joinpath("chunks.expected.json").read_text(encoding="utf-8"))
        body = rag.parse_document(ROOT.joinpath(expected["document"]).read_text(encoding="utf-8"))["body"]

        self.assertEqual(rag.split_markdown(body, expected["max_chars"]), expected["chunks"])

    def test_overlong_paragraph_is_split_by_lines(self):
        chunks = rag.split_markdown("第一行\n第二行\n这一行本身就超过了上限\n第四行", 7)

        self.assertEqual([c["text"] for c in chunks], ["第一行\n第二行", "这一行本身就超过了上限", "第四行"])
        self.assertEqual([c["start_line"] for c in chunks], [1, 3, 4])

    def test_cosine(self):
        self.assertAlmostEqual(rag.cosine([1, 2, 3], [2, 4, 6]), 1.0)
        self.assertAlmostEqual(rag.cosine([1, 0], [0, 1]), 0.0)
        with self.assertRaises(ValueError):
            rag.cosine([1, 2, 3], [1, 2])

    def test_chunks_the_asker_may_not_see_never_enter_the_ranking(self):
        chunks = knowledge_base()
        query = [0.0, 0.0, 1.0]

        member = rag.retrieve(chunks, query, ["public"], top_k=50)
        moderator = rag.retrieve(chunks, query, ["public", "moderators"], top_k=50)

        self.assertNotIn("moderators", [r["chunk"]["audience"] for r in member])
        self.assertEqual(moderator[0]["chunk"]["heading"], "版主手册 > 违规帖处理")

    def test_answers_with_citations_that_point_back_to_the_source(self):
        sent = []
        send = model_says({"answerable": True, "answer": "购买后 7 天内可以申请退款 [1]。", "citations": [1]}, sent)

        result = rag.answer(QUESTION + "？关键词：退款", chunks=knowledge_base(), audiences=["public"],
                            model="test-model", embed=embed, send=send)

        self.assertEqual(result["citations"], [
            {"number": 1, "document": "course-faq.md", "heading": "课程常见问题 > 退款", "start_line": 10, "end_line": 12}])
        self.assertTrue(sent[0]["input"].startswith("资料：\n[1] 课程常见问题 > 退款\n购买后 7 天内可以申请退款"))
        self.assertNotIn("审核备注", sent[0]["input"])  # 版主手册里的「退款审核」没有进入普通用户的上下文
        self.assertEqual(sent[0]["text"]["format"]["schema"], rag.ANSWER_SCHEMA)

    def test_untraceable_citations_are_rejected(self):
        for bad in ({"answerable": True, "answer": "30 天内都可以退 [7]。", "citations": [7]},
                    {"answerable": True, "answer": "30 天内都可以退。", "citations": []},
                    {"answerable": True, "answer": "可以 [1]，另见 [2]。", "citations": [1]},
                    "购买后 7 天内可以申请退款。"):
            with self.subTest(bad=bad), self.assertRaisesRegex(RuntimeError, "引用检查"):
                rag.answer("退款", chunks=knowledge_base(), audiences=["public"], model="m", embed=embed,
                           send=model_says(bad, []), top_k=1)

    def test_model_is_not_called_when_nothing_was_retrieved(self):
        sent = []

        result = rag.answer("今天天气怎么样", chunks=knowledge_base(), audiences=["public"], model="m",
                            embed=embed, send=model_says({}, sent))

        self.assertEqual(result, {"answerable": False, "text": rag.NO_MATERIAL, "citations": []})
        self.assertEqual(sent, [])

    def test_material_is_trimmed_to_the_budget(self):
        results = rag.retrieve(knowledge_base(), [1.0, 0.0, 0.0], ["public"], top_k=50)
        first = f"[1] {results[0]['chunk']['heading']}\n{results[0]['chunk']['text']}"

        context = rag.build_context(results, budget=len((first + "\n\n").encode("utf-8")))

        self.assertEqual(context["text"], first)


if __name__ == "__main__":
    unittest.main()
