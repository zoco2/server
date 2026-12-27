<?php
declare(strict_types=1);

namespace app\api\logic\assistant;

use app\api\logic\mobile_ops\Problem;
use think\facade\Db;

/** 一问一答一个回合。会话归属、待确认参数和执行结果都以服务器记录为准。 */
final class Conversation
{
    private const PAGE = 24;

    public function __construct(private Actor $actor) {}

    public function run(array $input): array
    {
        $action = Problem::text($input, 'action', 20, '操作');
        $this->actor->throttle(in_array($action, ['ask', 'decide'], true) ? $action : 'read');
        return match ($action) {
            'desk' => $this->desk($input),
            'history' => $this->history($input),
            'ask' => $this->ask($input),
            'decide' => $this->decide($input),
            'feedback' => $this->feedback($input),
            'archive' => $this->archive($input),
            default => throw new Problem('助手不支持这项操作'),
        };
    }

    private function threads()
    {
        return Db::name('assistant_thread')->where($this->actor->scope)->where('archived_at', 0);
    }

    private function thread(int $id, bool $lock = false): array
    {
        $row = $this->threads()->where('id', $id)->lock($lock)->find();
        Problem::allow($row, '会话不存在或已归档，请重新选择');
        return $row;
    }

    private function desk(array $input): array
    {
        $page = Problem::id($input['page'] ?? 1, 'page');
        Problem::need($page <= 10000, '页码超出范围');
        $pending = Db::name('assistant_turn')
            ->whereIn('thread_id', Db::raw($this->threads()->field('id')->buildSql()))
            ->where(function ($q) {
                $q->where('state', 'processing')->whereOr(function ($p) {
                    $p->where('state', 'pending')->where('expires_at', '>', time());
                });
            });
        $waiting = ($input['pending'] ?? false) === true;
        // 手机确认页按操作分页。即使预览早于最近 24 条对话也能直接找到，且不下发执行快照。
        $queue = $this->actor->mobile && $waiting && ($input['queue'] ?? false) === true;
        if ($queue) {
            $query = (clone $pending)->field('id,thread_id,state,expires_at,answer,question,feedback,created_at')
                ->order('id desc');
        } else {
            $query = $this->threads()->field('id,title,updated_at')->order('updated_at desc,id desc');
            if ($waiting) {
                $query->whereIn('id', Db::raw((clone $pending)->field('thread_id')->buildSql()));
            }
        }
        $rows = $query->limit(($page - 1) * self::PAGE, self::PAGE + 1)->select()->toArray();
        $guides = new Guides($this->actor);
        $ai = Writing::available($this->actor);
        $top = array_slice($rows, 0, self::PAGE);
        $extra = $this->actor->mobile ? ['serverTime' => time()] : [];
        if ($queue) {
            $extra['queue'] = array_map([self::class, 'present'], $top);
        }
        return $extra + [
            'threads' => $queue ? [] : array_map([self::class, 'header'], $top),
            'more' => count($rows) > self::PAGE,
            'pending' => $pending->count(),
            'guides' => $guides->menu(),
            'suggestions' => $guides->suggestions(),
            'model' => $ai,
            'quick' => QuickActions::menu($this->actor, $ai),
        ];
    }

    private static function header(array $row): array
    {
        return ['id' => (int)$row['id'], 'title' => $row['title'], 'updatedAt' => (int)$row['updated_at']];
    }

    private static function present(array $row): array
    {
        $state = $row['state'];
        if ($state === 'pending' && (int)$row['expires_at'] <= time()) {
            $state = 'expired';
        }
        $answer = json_decode($row['answer'], true, flags: JSON_THROW_ON_ERROR);
        unset($answer['_slot']);
        return [
            'id' => (int)$row['id'],
            'threadId' => (int)$row['thread_id'],
            'question' => $row['question'],
            'answer' => $answer,
            'state' => $state,
            'feedback' => is_null($row['feedback']) ? null : (bool)$row['feedback'],
            'expiresAt' => (int)$row['expires_at'],
            'createdAt' => (int)$row['created_at'],
        ];
    }

    private function history(array $input): array
    {
        $thread = $this->thread(Problem::id($input['thread'] ?? null));
        $query = Db::name('assistant_turn')->where('thread_id', $thread['id']);
        if (!empty($input['before'])) {
            $query->where('id', '<', Problem::id($input['before']));
        }
        $rows = $query->order('id desc')->limit(self::PAGE + 1)->select()->toArray();
        return [
            'thread' => self::header($thread),
            'more' => count($rows) > self::PAGE,
            'turns' => array_map([self::class, 'present'], array_reverse(array_slice($rows, 0, self::PAGE))),
        ];
    }

    private function replay(string $request, string $digest): ?array
    {
        $row = Db::name('assistant_turn')->where('request_hash', $request)->find();
        if (!$row) {
            return null;
        }
        $thread = $this->thread((int)$row['thread_id']);
        Problem::need(hash_equals($row['payload_hash'], $digest), '请求内容已更改，请重新发送', '', 409);
        return ['thread' => self::header($thread), 'turn' => self::present($row)];
    }

    private function ask(array $input): array
    {
        $question = Problem::text($input, 'text', 1800, '问题');
        Problem::need(!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $question), '请删除不可见控制字符', 'text');
        Problem::need(!preg_match('/(?:\bBearer\s+[a-zA-Z0-9._-]{10,}|(?:api[_ -]?key|password|密钥|密码|验证码|激活码|access[_ -]?token|secret)\s*[:：=是]\s*\S+|\bsk-[a-zA-Z0-9_-]{12,})/iu', $question),
            '请移除密码、密钥或验证码等敏感信息后再提问', 'text');
        $thread = !empty($input['thread']) ? Problem::id($input['thread']) : 0;
        $page = Problem::text($input, 'context', 40, '页面', false);
        $reference = !empty($input['reference']) ? Problem::id($input['reference'], 'reference') : 0;
        $deep = ($input['deep'] ?? false) === true;
        $request = hash('sha256', json_encode([$this->actor->scope, Problem::requestKey($input)], JSON_THROW_ON_ERROR));
        $digest = hash('sha256', json_encode([$thread, $question, $page, $deep, $reference], JSON_THROW_ON_ERROR));
        $existing = $this->replay($request, $digest);
        if ($existing) {
            return $existing;
        }
        $create = function () use ($thread, $question, $page, $deep, $reference, $request, $digest) {
            $now = time();
            if ($thread) {
                $this->thread($thread, true);
            } else {
                $thread = (int)Db::name('assistant_thread')->insertGetId($this->actor->scope + [
                    'title' => mb_substr(preg_replace('/\s+/u', ' ', $question), 0, 48),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $turns = Db::name('assistant_turn')->where('thread_id', $thread);
            $last = (clone $turns)->order('id desc')->find();
            if ($reference) {
                $last = (clone $turns)->where('id', $reference)->find();
                Problem::allow($last, '这条内容不在当前对话中');
            }
            $prior = $last ? self::present($last) : [];
            if ($last && in_array($prior['state'], ['pending', 'answered'], true) && !$deep) {
                $prior['_slot'] = json_decode($last['answer'], true, flags: JSON_THROW_ON_ERROR)['_slot'] ?? [];
            }
            $answer = (new Intent($this->actor))->reply($question, $page, $prior, $deep);
            $plan = $answer['_plan'] ?? [];
            unset($answer['_plan']);
            $op = $plan['kind'] ?? '';
            if ($op !== '' && $last) {
                // 已锁住会话。只锁旧预览的主键，避免空范围更新阻塞相邻会话的新回合。
                $old = (clone $turns)->where('state', 'pending')->column('id');
                if ($old) {
                    Db::name('assistant_turn')->whereIn('id', $old)->update([
                        'state' => 'superseded', 'snapshot' => '[]', 'updated_at' => $now,
                    ]);
                }
            }
            $id = (int)Db::name('assistant_turn')->insertGetId([
                'thread_id' => $thread, 'request_hash' => $request, 'payload_hash' => $digest,
                'question' => $question, 'answer' => self::encode($answer), 'operation' => $op,
                'snapshot' => self::encode($plan), 'state' => $op ? 'pending' : 'answered',
                'expires_at' => $op ? $now + 900 : 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->threads()->where('id', $thread)->update(['updated_at' => $now]);
            $this->actor->audit($thread, $id, $op ?: ($answer['topic'] ?? 'help'), $op ? 'preview' : 'answer');
            return $this->replay($request, $digest);
        };
        for ($attempt = 0; ; $attempt++) {
            try {
                return Db::transaction($create);
            } catch (\think\db\exception\PDOException $e) {
                $code = (int)($e->getData()['PDO Error Info']['Driver Error Code'] ?? 0);
                if (!in_array($code, [1062, 1213], true)) {
                    throw $e;
                }
                // 只重试已回滚的提问事务，绝不在这里执行批准或调用模型。
                $winner = $this->replay($request, $digest);
                if ($winner) {
                    return $winner;
                }
                if ($code !== 1213 || $attempt >= 2) {
                    throw $e;
                }
                usleep(random_int(5000, 25000) * ($attempt + 1));
            }
        }
    }

    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function lockedTurn(array $input): array
    {
        $thread = Problem::id($input['thread'] ?? null);
        $this->thread($thread, true);
        $turn = Db::name('assistant_turn')->where(['id' => Problem::id($input['id'] ?? null), 'thread_id' => $thread])
            ->lock(true)->find();
        Problem::allow($turn, '没有找到这条对话');
        return $turn;
    }

    private function change(array $turn, string $state, array $answer, int $target = 0): array
    {
        $now = time();
        $fields = ['state' => $state, 'answer' => self::encode($answer), 'updated_at' => $now];
        if ($turn['state'] === 'pending') {
            $fields['decided_at'] = $now;
        }
        if ($state !== 'processing') {
            $fields['snapshot'] = '[]';
        }
        Db::name('assistant_turn')->where('id', $turn['id'])->update($fields);
        $this->threads()->where('id', $turn['thread_id'])->update(['updated_at' => $now]);
        $this->actor->audit((int)$turn['thread_id'], (int)$turn['id'], $turn['operation'], $state, $target);
        return ['turn' => self::present($fields + $turn)];
    }

    private function decide(array $input): array
    {
        $decision = $input['decision'] ?? '';
        Problem::need(in_array($decision, ['approve', 'reject', 'check'], true), '请选择确认或取消');
        $result = Db::transaction(function () use ($input, $decision) {
            $row = $this->lockedTurn($input);
            $answer = self::present($row)['answer'];
            if ($row['state'] === 'processing') {
                return ['model' => $row, 'check' => true];
            }
            if ($row['state'] !== 'pending' || $decision === 'check') {
                return ['turn' => self::present($row)];
            }
            if ((int)$row['expires_at'] <= time()) {
                return $this->change($row, 'expired', $answer);
            }
            if ($decision === 'reject') {
                return $this->change($row, 'cancelled', $answer);
            }
            $this->actor->verifyWriter();
            $plan = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
            if ($plan['kind'] === 'model') {
                $this->actor->throttle('model');
                Writing::check($this->actor, $plan);
                $this->change($row, 'processing', $answer);
                return ['model' => $row, 'check' => false];
            }
            Problem::allow(Availability::flag('writes_enabled'), '本站已暂停助手写入');
            $receipt = (new Operations($this->actor))->apply($plan, (int)$row['id']);
            return $this->change($row, 'done', $receipt['answer'], $receipt['target']);
        });
        if (!isset($result['model'])) {
            return $result;
        }
        // 先提交审批和状态，再通过 Model Hub 的固定请求号预占和派发。核对只读取原单。
        $receipt = Writing::execute($this->actor, $result['model'], $result['check']);
        return Db::transaction(function () use ($input, $receipt) {
            $row = $this->lockedTurn($input);
            if ($row['state'] !== 'processing' || !$receipt
                || ($receipt['state'] === 'processing' && self::encode($receipt['answer']) === $row['answer'])) {
                return ['turn' => self::present($row)];
            }
            return $this->change($row, $receipt['state'], $receipt['answer'], $receipt['target']);
        });
    }

    private function feedback(array $input): array
    {
        Problem::need(is_bool($input['resolved'] ?? null), '请选择反馈');
        return Db::transaction(function () use ($input) {
            $row = $this->lockedTurn($input);
            Db::name('assistant_turn')->where('id', $row['id'])->update(['feedback' => (int)$input['resolved']]);
            return ['saved' => true];
        });
    }

    private function archive(array $input): array
    {
        return Db::transaction(function () use ($input) {
            $thread = Problem::id($input['thread'] ?? null);
            $this->thread($thread, true);
            $query = Db::name('assistant_turn')->where('thread_id', $thread);
            Problem::need(!(clone $query)->where('state', 'processing')->find(), '请先核对本次生成的结果');
            $query->where('state', 'pending')->update(['state' => 'cancelled', 'snapshot' => '[]', 'updated_at' => time()]);
            $this->threads()->where('id', $thread)->update(['archived_at' => time()]);
            $this->actor->audit($thread, 0, 'thread', 'archive');
            return ['archived' => true];
        });
    }
}
