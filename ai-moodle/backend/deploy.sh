#!/usr/bin/env bash
set -euo pipefail
project_dir="$(cd "$(dirname "$0")/.." && pwd)"
plugin_dir="${1:-/home/ldrshza/twst-docker/moodle-lab/moodle/public/local/aiagent}"
test -f "$plugin_dir/chat.php"
(cd "$project_dir/frontend" && npm run build)
mkdir -p "$plugin_dir/platform"
cp "$project_dir/backend/moodle/platform_workflow.php" "$plugin_dir/classes/platform_workflow.php"
cp "$project_dir/backend/moodle/platform.php" "$plugin_dir/platform.php"
cp "$project_dir/ai/local_aiagent/agent.js" "$plugin_dir/agent.js"
cp "$project_dir/ai/local_aiagent/classes/agent.php" "$plugin_dir/classes/agent.php"
cp "$project_dir/backend/moodle/platform-api.php" "$plugin_dir/platform-api.php"
cp -r "$project_dir/frontend/dist/." "$plugin_dir/platform/"
printf 'Готово: /local/aiagent/platform.php\n'
