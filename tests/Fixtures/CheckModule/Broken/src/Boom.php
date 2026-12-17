<?php

// VAL-2e fixture: the check is STATIC. If anything ever ran this file it would leave the marker the test looks for, and throw.
file_put_contents(sys_get_temp_dir().DIRECTORY_SEPARATOR.'easyco-check-module-fixture-ran', 'executed');

throw new RuntimeException('the module was executed by the checker');
