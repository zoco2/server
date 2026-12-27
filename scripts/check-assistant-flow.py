#!/usr/bin/env python3
"""本地独立测试库验收。默认仅读取目录。--write-fixtures 写测试会话、任务和回执，不调用模型。"""
import argparse
import concurrent.futures
import http.client
import json
import os
from pathlib import Path
import secrets
import sys


class CheckFailed(Exception):
    pass


def require(condition, reason):
    if not condition:
        raise CheckFailed(reason)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', type=int, required=True, help='监听 127.0.0.1 的测试服务端口')
    parser.add_argument('--fixture', type=Path, required=True, help='专用账号的临时 JSON 文件，权限 600')
    parser.add_argument('--write-fixtures', action='store_true', help='仅在可丢弃的测试库启用')
    args = parser.parse_args()
    require(1 <= args.port <= 65535, '端口错误')
    require(args.fixture.is_file() and not args.fixture.is_symlink(), '请使用本地临时配置文件')
    if os.name == 'posix':
        meta = args.fixture.stat()
        require(meta.st_uid == os.getuid() and not meta.st_mode & 0o077, '请将文件权限设为 600')
    fixture = json.loads(args.fixture.read_text(encoding='utf8'))
    roles = ('pc', 'manager', 'employee')
    require(all(fixture.get(r) for r in roles) and int(fixture['tenant']) > 0, '测试站点和三个身份均为必需项')

    def call(role, action='', *, op='assistant', deny=False, public=False, **body):
        pc = role == 'pc'
        path = '/api/marketing_assistant/run' if pc else '/api/mobile_ops/run'
        headers = {'Content-Type': 'application/json', 'tenant-id': str(fixture['tenant']), 'terminal': '4'}
        if not public:
            headers['token' if pc else 'Access-Token'] = fixture[role]
        if not pc:
            body['op'] = op
        if action:
            body['action'] = action
        connection = http.client.HTTPConnection('127.0.0.1', args.port, timeout=15)
        try:
            connection.request('POST', path, json.dumps(body).encode(), headers)
            response = connection.getresponse()
            require(300 > response.status or response.status >= 400, '测试服务不允许重定向')
            if args.write_fixtures:
                require(response.getheader('X-MT-Isolated') == '1', '测试服务未确认隔离，已停止')
            result = json.loads(response.read())
        finally:
            connection.close()
        code = result.get('code')
        require(code != -2, '请先完成美拓站点安装，再检查助手')
        if deny:
            require(code in (0, 401, 403, 409, -1) and not (result.get('data') or {}).get('turn'),
                    '权限或请求防重校验未生效')
            return
        require(code == 1, role + ' ' + (action or op) + ' 请求失败，业务码 ' + str(code))
        return result['data']

    for role in ('pc', 'employee'):
        call(role, 'desk', public=True, deny=True)
    menus = {role: call(role, 'desk') for role in roles}
    require(all(menus[role]['guides'] for role in roles), '操作指南为空')
    require(not any(g['id'] == 'assign' for g in menus['employee']['guides']), '员工菜单包含派单')
    print('通过  登录保护、身份目录与基础服务')
    if not args.write_fixtures:
        return
    require(fixture.get('isolated') is True, '请使用独立测试库')
    for field in ('store', 'person', 'brand'):
        require(isinstance(fixture.get(field), str) and 1 <= len(fixture[field]) <= 50, '测试品牌、门店、姓名缺失')

    def ask(role, text, **fields):
        fields.setdefault('key', secrets.token_hex(16))
        answer = call(role, 'ask', text=text, **fields)['turn']
        require('snapshot' not in answer and '_plan' not in answer['answer'] and '_slot' not in answer['answer'],
                '私有执行参数不应出现在客户端')
        return answer

    def decide(role, turn, decision='approve'):
        require('model' not in turn['answer'] and turn['state'] == 'pending', '只允许确认预期业务预览')
        return call(role, 'decide', thread=turn['threadId'], id=turn['id'], decision=decision)['turn']

    def parallel(fn):
        with concurrent.futures.ThreadPoolExecutor(max_workers=7) as pool:
            return list(pool.map(lambda _: fn(), range(7)))

    guide = ask('pc', '如何添加门店')
    require(guide['state'] == 'answered' and len(guide['answer']['steps']) >= 2, '门店指南不可用')
    step = ask('pc', '第二步', thread=guide['threadId'])
    require(step['answer']['steps'] == guide['answer']['steps'][1:2], '教学定位错误')
    call('employee', 'history', thread=guide['threadId'], deny=True)
    note = ask('employee', '保存草稿：验收用临时草稿')
    require(decide('employee', note, 'reject')['state'] == 'cancelled', '取消未生效')
    require(decide('employee', note)['state'] == 'cancelled', '已取消操作被再次执行')
    print('通过  分步教学、会话隔离、拒绝后重放')

    name = '验收陈列' + secrets.token_hex(5)
    key = secrets.token_hex(16)
    text = '给{store}的{person}派经营任务，明天17:00前：'.format(**fixture) + name
    previews = parallel(lambda: ask('pc', text, key=key))
    pending = previews[0]
    require(all(item == pending for item in previews) and pending['answer'].get('confirm') == '确认创建任务', '预览不唯一或任务未匹配')
    require(fixture['brand'] in str(pending['answer']['rows']), '没有精确匹配测试品牌')
    call('pc', 'ask', text='其他内容', key=key, deny=True)
    call('employee', 'decide', id=pending['id'], thread=pending['threadId'], decision='approve', deny=True)
    listing = lambda: call('employee', op='tasks', search=name)
    require(listing()['total'] == 0, '尚未确认已产生任务')
    approved = parallel(lambda: decide('pc', pending))
    require(all(item == approved[0] and item['state'] == 'done' for item in approved), '并发确认返回不一致')
    tasks = listing()
    require(tasks['total'] == 1 and tasks['list'][0]['title'] == name, '任务缺失或重复')
    task_id = int(tasks['list'][0]['id'])
    print('通过  7 次并发提问和 7 次并发确认仅生成一份任务')

    receipt = ask('employee', '提交回执 #' + str(task_id) + '：已核对测试陈列')
    require(receipt['answer'].get('confirm') == '确认提交回执', '未生成文字回执预览')
    require(decide('employee', receipt)['state'] == 'done', '回执未完成')
    detail = call('manager', op='task', id=task_id)
    person = detail['people'][0]
    require(detail['review'] == 1 and len(detail['history']) == 1 and person['canReview'], '回执未进入验收')
    params = dict(op='review', id=task_id, recipient=person['id'], attempts=person['attempts'], approve=True)
    call('employee', deny=True, **params)
    call('manager', **params)
    lookup = ask('pc', fixture['brand'] + ' 查看手机经营任务「' + name + '」')
    require(any(name in row and '完成 1/1' in row for row in lookup['answer']['rows']), 'PC 端未读到完成结果')
    print('通过  员工回执、拒绝自审、店长验收及 PC 回读')


if __name__ == '__main__':
    try:
        main()
    except CheckFailed as exc:
        sys.exit('未通过  ' + str(exc))
    except Exception as exc:
        sys.exit('未通过  请检查服务和测试配置，异常类型 ' + type(exc).__name__)
