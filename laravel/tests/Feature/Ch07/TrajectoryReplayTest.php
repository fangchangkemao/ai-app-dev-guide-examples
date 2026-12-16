<?php

namespace Tests\Feature\Ch07;

use App\Agent\AgentRunner;
use App\Models\AgentRun;
use App\Models\CoursePurchase;
use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 第 7 章 AI Agent：轨迹回放。
 *
 * ch07-agent/trajectories/*.json 里是录好的模型响应序列和期望的结果。
 * 回放时模型的每一步都是固定的，被测的是循环本身：哪一步执行、哪一步等人、在哪里停。
 * Python / Node 版用同一批文件。
 */
class TrajectoryReplayTest extends AgentTestCase
{
    public static function trajectories(): array
    {
        $cases = [];
        foreach (glob(dirname(__DIR__, 4).'/ch07-agent/trajectories/*.json') as $file) {
            $cases[basename($file, '.json')] = [$file];
        }

        return $cases;
    }

    #[DataProvider('trajectories')]
    public function test_replay(string $file): void
    {
        $t = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        Carbon::setTestNow($t['today'].' 12:00:00');
        config(['services.agent.max_steps' => $t['limits']['max_steps'], 'services.agent.max_cost_usd' => $t['limits']['max_cost_usd'],
            'services.agent.price_per_million' => $t['price_per_million']]);
        $user = User::factory()->create(['id' => $t['user_id']]);
        foreach ($t['purchases'] as $purchase) {
            CoursePurchase::create(['purchased_at' => $purchase['purchased_at'].' 09:00:00'] + $purchase);
        }
        $this->fakeModel(...$t['responses']);
        $runner = app(AgentRunner::class);

        $run = $runner->advance($runner->start($user, $t['message']));
        foreach ($t['confirmations'] as $approved) {
            $this->assertSame(AgentRun::WAITING, $run->status, '轨迹里有确认，但运行没有在等待');
            $runner->advance($runner->confirm($run, $approved));
        }

        $this->assertSame($t['expect'], [
            'status' => $run->status,
            'stop_reason' => $run->stop_reason,
            'model_calls' => $run->model_calls,
            'refund_requests' => RefundRequest::count(),
            'answer' => $run->answer,
            'events' => $run->events(),
        ]);
        // 录好的响应正好用完：循环没有少问，也没有多问
        Http::assertSentCount(count($t['responses']));
        $this->assertEveryEarlierCallWasAnswered($t['responses']);
    }

    /** 第 N+1 次请求的输入里，必须带着前 N 次响应中每个工具调用的结果。 */
    private function assertEveryEarlierCallWasAnswered(array $responses): void
    {
        $expected = [];
        foreach (Http::recorded() as $index => [$request]) {
            $answered = collect($request['input'])->where('type', 'function_call_output')->pluck('call_id')->all();
            $this->assertSame($expected, $answered, "第 {$index} 次请求");
            foreach ($responses[$index]['output'] as $item) {
                if ($item['type'] === 'function_call') {
                    $expected[] = $item['call_id'];
                }
            }
        }
    }
}
