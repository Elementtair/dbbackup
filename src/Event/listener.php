<?php

declare(strict_types=1);

namespace ForkBB\Ext\DbBackup\Event;

use ForkBB\Core\Container;
use ForkBB\Core\Event;

class Listener
{
    public function __construct(protected Container $c)
    {
    }

    public function listen(Event $event): void
    {
        if (! $this->c->user->isAdmin) {
            return;
        }

        switch ($event->getName()) {
            case 'Controllers\\Routing:routing:beforeRoute':
                $this->onBeforeRoute($event);
                break;

            case 'Pages\\Admin:aNavigation:after':
                $this->onAdminNav($event);
                break;
        }
    }

    protected function onBeforeRoute(Event $event): void
    {
        $r = $event->router;

        // Page principale (affichage + import)
        $r->add(
            $r::DUO,
            '/admin/dbbackup',
            'AdminDbBackup:view',
            'AdminDbBackup'
        );

        // Route d'export brute (~ désactive le rendu HTML global)
        $r->add(
            $r::PST,
            '/admin/dbbackup/export',
            '~AdminDbBackup:export',
            'AdminDbBackupExport'
        );
    }

        protected function onAdminNav(Event $event): void
    {
        $this->c->Lang->load('dbbackup', '', \dirname(__DIR__, 2) . '/lang');

        $nav = $event->nav;
        $nav['dbbackup'] = [
            $this->c->Router->link('AdminDbBackup'),
            'Database backup nav',
        ];
        $event->nav = $nav;
    }

}
