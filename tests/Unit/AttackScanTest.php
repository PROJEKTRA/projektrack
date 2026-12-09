<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * QA-29: the attack scan on main (a4140a6) failed with "Failed to start the
 * main proxy: java.net.BindException Address already in use". ZAP had picked a
 * random free port, which a connection of the scan took before ZAP bound it.
 * Each scan names its own port below the Linux ephemeral range.
 */

it('starts ZAP on its own fixed port below the ephemeral range for each scan', function (): void {
    $spec = (string) file_get_contents(dirname(__DIR__).'/dast/zap.spec.ts');

    expect($spec)->toContain("'-P', String(ZAP_PORTS[name])");
    expect(preg_match('/const ZAP_PORTS = \{([^}]*)\}/', $spec, $match))->toBe(1);
    preg_match_all('/:\s*(\d+)/', $match[1], $ports);

    expect($ports[1])->toHaveCount(2);
    expect(array_unique($ports[1]))->toHaveCount(2);
    foreach ($ports[1] as $port) {
        expect((int) $port)->toBeGreaterThan(1024)->toBeLessThan(32768);
    }
});
