<?php

declare(strict_types=1);

/** Política de Privacidade (pública, sem login): /privacidade */

require_once __DIR__ . '/app/legal_pages.php';

$i = legal_info();
$c = h($i['company']);
legal_page_header('Política de Privacidade', 'privacidade');
?>
<p>Esta política explica como a <strong><?= $c ?></strong> coleta, usa, guarda e protege dados pessoais no sistema de gestão de atendimento domiciliar em saúde e nos canais de comunicação ligados a ele, como o WhatsApp. Ela segue a Lei Geral de Proteção de Dados (Lei nº 13.709/2018, “LGPD”).</p>

<h2>1. Quem é o responsável pelos dados</h2>
<p>A <?= $c ?><?= $i['cnpj'] !== '' ? ', CNPJ ' . h($i['cnpj']) : '' ?><?= $i['address'] !== '' ? ', com endereço em ' . h($i['address']) : '' ?><?= $i['cnpj'] !== '' || $i['address'] !== '' ? ',' : '' ?> é a controladora dos dados tratados no sistema. Dúvidas e pedidos sobre seus dados: <?= legal_contact_html($i) ?>.</p>

<h2>2. Quais dados tratamos</h2>
<ul>
  <li><strong>Profissionais de saúde:</strong> nome, CPF, contatos, registro no conselho de classe, especialidade, documentos, dados bancários para repasse e histórico de atendimentos.</li>
  <li><strong>Pacientes e responsáveis:</strong> dados de identificação e contato, endereço do atendimento, operadora ou plano de saúde, autorizações e informações de saúde necessárias ao atendimento (dados pessoais sensíveis).</li>
  <li><strong>Clientes e operadoras:</strong> dados de contato dos representantes e dados das solicitações enviadas.</li>
  <li><strong>Conversas pelo WhatsApp e e-mail:</strong> número de telefone, nome de perfil, mensagens, arquivos, áudios e horários das conversas com a nossa equipe.</li>
  <li><strong>Usuários do sistema:</strong> nome, e-mail, perfil de acesso e registros de uso (data, hora e ações), para segurança e auditoria.</li>
</ul>

<h2>3. Para que usamos os dados</h2>
<ul>
  <li>Organizar, agendar, executar e acompanhar os atendimentos de saúde;</li>
  <li>Encontrar e selecionar profissionais para cada atendimento (captação);</li>
  <li>Falar com profissionais, pacientes, responsáveis e operadoras, inclusive pelo WhatsApp;</li>
  <li>Pedir autorizações, faturar, fazer repasses e cumprir obrigações fiscais e contábeis;</li>
  <li>Cumprir obrigações legais e regulatórias da área da saúde e nos defender em processos;</li>
  <li>Manter o sistema seguro, prevenir fraudes e registrar quem acessou o quê.</li>
</ul>

<h2>4. Bases legais</h2>
<p>Tratamos os dados com base na execução de contrato e de procedimentos preliminares (art. 7º, V), no cumprimento de obrigação legal ou regulatória (art. 7º, II), no exercício regular de direitos (art. 7º, VI), no legítimo interesse (art. 7º, IX) e, quando necessário, no consentimento (art. 7º, I). Dados de saúde são tratados para a tutela da saúde, por profissionais e serviços de saúde (art. 11, II, “f”), e para cumprir obrigações legais (art. 11, II, “a”).</p>

<h2>5. WhatsApp e serviços da Meta</h2>
<p>Usamos o WhatsApp (inclusive a API oficial do WhatsApp Business, da Meta) para conversar com você. As mensagens trocadas com a nossa equipe ficam guardadas no sistema para dar continuidade ao atendimento. A Meta trata os dados da plataforma conforme as políticas dela. <strong>Não usamos Login do Facebook e não coletamos dados do seu perfil do Facebook ou Instagram.</strong> Veja como pedir a exclusão em <a href="/exclusao-de-dados">Exclusão de dados</a>.</p>

<h2>6. Com quem compartilhamos</h2>
<p>Só compartilhamos o necessário com: operadoras e planos de saúde contratantes; profissionais designados para o atendimento; prestadores que nos ajudam a operar (hospedagem, e-mail, WhatsApp, assinatura eletrônica, emissão de notas e inteligência artificial para organizar solicitações), que tratam os dados sob nossas instruções; e autoridades, quando a lei exigir. Não vendemos dados pessoais.</p>

<h2>7. Por quanto tempo guardamos</h2>
<p>Guardamos os dados enquanto durar a relação com você e depois pelo prazo exigido em lei. Registros de atendimento em saúde, documentos fiscais e contratos têm prazos legais de guarda. Passados esses prazos, os dados são eliminados ou anonimizados.</p>

<h2>8. Segurança</h2>
<p>Usamos conexão criptografada (HTTPS), controle de acesso por perfil, senhas protegidas, criptografia de dados sensíveis guardados, registros de auditoria e cópias de segurança. Nenhum sistema é totalmente imune a incidentes; se houver um incidente relevante, avisaremos os titulares e a ANPD conforme a LGPD.</p>

<h2>9. Seus direitos</h2>
<p>Você pode confirmar se tratamos seus dados, acessá-los, corrigi-los, pedir anonimização, bloqueio ou eliminação, portabilidade, informações sobre compartilhamento e revogar o consentimento. Saiba como em <a href="/lgpd">LGPD e seus direitos</a>.</p>

<h2>10. Cookies</h2>
<p>O sistema usa apenas cookies necessários para manter a sessão de quem faz login. Não usamos cookies de publicidade.</p>

<h2>11. Alterações</h2>
<p>Esta política pode ser atualizada. A data da última atualização fica no topo da página.</p>
<?php
legal_page_footer();
