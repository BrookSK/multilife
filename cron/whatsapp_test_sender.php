<?php

declare(strict_types=1);

/**
 * CRON: envio de teste programado (Configurações → WhatsApp → Envio de teste programado).
 *
 * Não precisa agendar à parte: cron/integration_jobs_run.php (a cada minuto) já
 * chama a mesma rodada. Este arquivo serve para rodar só os testes:
 *   php cron/whatsapp_test_sender.php token=SEU_CRON_TOKEN
 *   (ou https://<site>/cron/whatsapp_test_sender.php?token=<cron.token>)
 */

require_once __DIR__ . '/_bootstrap.php';

ignore_user_abort(true);
@set_time_limit(120);

$n = wa_test_tick(90);
echo 'Envio de teste: ' . $n . " programação(ões) enviada(s) nesta rodada.\n";
