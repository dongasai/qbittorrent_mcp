#!/usr/bin/env bash
# 本地复现 CI 的 docker 冒烟步骤（与 .github/workflows/ci.yml 中的脚本逐行对应）
# 用法：bash scripts/smoke-prod.sh [镜像tag]
set -euo pipefail

REF="${1:-qbittorrent-mcp:prodtest}"
HOST_PORT="${HOST_PORT:-34099}"
WORK="$(mktemp -d)"
trap 'docker rm -f smoke >/dev/null 2>&1 || true; rm -rf "$WORK"' EXIT

docker rm -f smoke >/dev/null 2>&1 || true

docker run -d --name smoke \
  -e QBITTORRENT_URL=http://127.0.0.1:1 \
  -e QBITTORRENT_USERNAME=ci-smoke \
  -e QBITTORRENT_PASSWORD=ci-smoke \
  -e QBITTORRENT_TIMEOUT=2 \
  -e QBITTORRENT_VERIFY_SSL=false \
  -p "127.0.0.1:${HOST_PORT}:34009" \
  "$REF" > /dev/null

for i in $(seq 1 40); do
  if curl -fsS -m 3 "http://127.0.0.1:${HOST_PORT}/status.json" > "$WORK/status.json"; then
    echo "/status.json 已就绪"
    break
  fi
  if [ "$i" -eq 40 ]; then
    echo "::error::/status.json 未能在 80s 内就绪"
    docker logs smoke
    exit 1
  fi
  sleep 2
done

echo "--- /status.json ---"
head -c 600 "$WORK/status.json"
echo

echo "--- MCP initialize ---"
curl -fsS -m 10 -D "$WORK/h.txt" -o "$WORK/init.json" \
  -X POST "http://127.0.0.1:${HOST_PORT}/mcp/qbittorrent" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"ci","version":"1"}}}'

SID="$(grep -i '^mcp-session-id:' "$WORK/h.txt" | awk '{print $2}' | tr -d '\r')"
test -n "$SID" || { echo "::error::未拿到 Mcp-Session-Id"; exit 1; }
echo "session: $SID"

echo "--- MCP tools/list ---"
curl -fsS -m 10 -o "$WORK/tools.json" \
  -X POST "http://127.0.0.1:${HOST_PORT}/mcp/qbittorrent" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H "Mcp-Session-Id: $SID" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'

TOOL_COUNT="$(python3 -c "
import json, re, sys
raw = open('$WORK/tools.json').read()
m = re.search(r'\{.*\}', raw, re.S)
if not m:
    sys.exit('no json found')
print(len(json.loads(m.group(0))['result']['tools']))
")"
echo "tools: $TOOL_COUNT"
if [ "$TOOL_COUNT" -ne 17 ]; then
  echo "::error::期望 17 个工具，实际 $TOOL_COUNT"
  docker logs smoke
  exit 1
fi

echo "冒烟测试通过：$REF"
