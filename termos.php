<?php

declare(strict_types=1);

/** Termos de Uso (públicos, sem login): /termos */

require_once __DIR__ . '/app/legal_pages.php';

$i = legal_info();
$c = h($i['company']);
legal_page_header('Termos de Uso', 'termos');
?>
<p>Estes termos regem o uso do sistema e dos canais de atendimento da <strong><?= $c ?></strong>, incluindo os links enviados por WhatsApp e e-mail. Ao usar o sistema ou esses links, você concorda com estes termos e com a <a href="/privacidade">Política de Privacidade</a>.</p>

<h2>1. O que é o serviço</h2>
<p>O sistema organiza atendimentos domiciliares em saúde: recebe solicitações de operadoras e clientes, encontra profissionais, agenda e acompanha atendimentos, cuida de documentos, autorizações, faturamento e repasses, e permite a comunicação pelo WhatsApp e e-mail.</p>

<h2>2. Quem pode usar</h2>
<ul>
  <li><strong>Equipe interna e parceiros autorizados:</strong> com usuário e senha próprios, dentro do perfil de acesso liberado;</li>
  <li><strong>Profissionais de saúde:</strong> para se candidatar, enviar documentos, ver atendimentos e registros;</li>
  <li><strong>Pacientes, responsáveis e operadoras:</strong> pelos links e canais enviados pela <?= $c ?>.</li>
</ul>

<h2>3. Responsabilidades de quem usa</h2>
<ul>
  <li>Informar dados verdadeiros e mantê-los atualizados;</li>
  <li>Guardar a senha em sigilo e não emprestar o acesso. Avise-nos se suspeitar de uso indevido;</li>
  <li>Usar os dados de pacientes e profissionais só para o atendimento, com sigilo profissional;</li>
  <li>Não tentar acessar áreas sem permissão, copiar dados em massa ou atrapalhar o funcionamento do sistema;</li>
  <li>Não enviar conteúdo ilegal, ofensivo ou que viole direitos de terceiros.</li>
</ul>

<h2>4. Comunicação pelo WhatsApp</h2>
<p>Ao falar com a <?= $c ?> pelo WhatsApp, você aceita receber mensagens sobre atendimentos, oportunidades de trabalho (para profissionais), documentos e avisos operacionais. Você pode pedir para não receber mensagens que não sejam necessárias ao atendimento em andamento, respondendo à conversa ou pelo contato abaixo. O uso do WhatsApp também segue os termos da Meta.</p>

<h2>5. Conteúdo clínico</h2>
<p>As informações clínicas são registradas pelos profissionais responsáveis pelo atendimento. O sistema é uma ferramenta de gestão e não substitui a avaliação de um profissional de saúde. Em emergência, procure o serviço de urgência (SAMU 192).</p>

<h2>6. Disponibilidade</h2>
<p>Trabalhamos para manter o sistema no ar, mas podem ocorrer interrupções para manutenção ou por falhas de terceiros (internet, hospedagem, WhatsApp). Não respondemos por danos causados por essas indisponibilidades, salvo quando a lei determinar.</p>

<h2>7. Suspensão de acesso</h2>
<p>Podemos suspender ou encerrar acessos que violem estes termos, a lei ou que coloquem em risco a segurança de dados.</p>

<h2>8. Propriedade intelectual</h2>
<p>O sistema, sua marca e seus conteúdos pertencem à <?= $c ?> ou a seus licenciantes. O uso não transfere nenhum direito sobre eles.</p>

<h2>9. Alterações e lei aplicável</h2>
<p>Estes termos podem mudar; a data da última atualização fica no topo. Eles seguem a lei brasileira.</p>

<h2>10. Contato</h2>
<p><?= legal_contact_html($i) ?>.</p>
<?php
legal_page_footer();
