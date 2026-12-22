<?php
require(__DIR__ . '/../../config.php');
require_login(null, false);
redirect(new moodle_url('/local/aiagent/platform.php'));
