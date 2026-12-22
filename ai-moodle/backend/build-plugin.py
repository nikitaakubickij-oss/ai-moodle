#!/usr/bin/env python3
"""Build the Moodle ZIP with a single aiagent/ root, without host configuration."""
from pathlib import Path
import shutil, subprocess, tempfile, zipfile
root=Path(__file__).resolve().parents[1]
subprocess.run(['npm','run','build'],cwd=root/'frontend',check=True)
out=root/'dist';out.mkdir(exist_ok=True)
with tempfile.TemporaryDirectory(prefix='aiagent-package-') as temp:
    plugin=Path(temp)/'aiagent'
    shutil.copytree(root/'ai/local_aiagent',plugin)
    for name in ['platform.php','platform-api.php']:
        shutil.copy2(root/'backend/moodle'/name,plugin/name)
    shutil.copy2(root/'backend/moodle/platform_workflow.php',plugin/'classes/platform_workflow.php')
    shutil.copytree(root/'frontend/dist',plugin/'platform',dirs_exist_ok=True)
    with zipfile.ZipFile(out/'local_aiagent.zip','w',zipfile.ZIP_DEFLATED) as archive:
        for path in sorted(plugin.rglob('*')):
            if path.is_file():archive.write(path,path.relative_to(plugin.parent))
print(out/'local_aiagent.zip')
