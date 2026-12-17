<?php

/**
 * Before the removal: no more scheduled tasks, and the addresses of the secondary that the extension added among those
 * allowed to transfer the zones go away, as when NSP is switched off. What was created in the Esapanel stays there.
 * When those addresses cannot be removed, the removal stops: the secondary would keep transferring every zone of Plesk.
 */
pm_Context::init('esapanel');

$store = new Modules_Esapanel_Store();
$connections = new Modules_Esapanel_Connections($store);
$nsp = new Modules_Esapanel_Nsp($store, $connections);

try {
    Modules_Esapanel_Runner::withNspLock(function () use ($connections, $nsp, $store) {
        foreach (array_keys($connections->all()) as $id) {
            $state = $nsp->state($id);

            if ($state['acl_added'] !== []) {
                (new Modules_Esapanel_Plesk())->disallowTransfer($state['acl_added']);
                $state['acl_added'] = [];
                $state['active'] = false;
                $store->set('nsp.' . $id, $state);
            }
        }
    });
} catch (Modules_Esapanel_Exception $exception) {
    fwrite(STDERR, 'The addresses of the secondary DNS cannot be removed from those allowed to transfer the zones: ' . $exception->getMessage() . ' Deactivate the secondary DNS in the extension, then remove it again.' . PHP_EOL);
    exit(1);
}

pm_Scheduler::getInstance()->removeAllTasks();
