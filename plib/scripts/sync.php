<?php

/**
 * Every 5 minutes: every connected Esapanel follows Plesk, then the lists of the zones that name the secondary DNS of
 * NSP, sent when they changed.
 */
pm_Context::init('esapanel');

Modules_Esapanel_Runner::runAll();
Modules_Esapanel_Runner::runNsp();
