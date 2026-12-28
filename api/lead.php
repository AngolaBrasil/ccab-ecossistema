<?php
/* =====================================================================
   Receptor único dos formulários do site da Câmara de Comércio Angola Brasil
   - Recebe o pedido (JSON) de qualquer formulário do ecossistema.
   - Classifica por ASSUNTO (Associação, Patrocínio, Afro Negrócio...).
   - Envia um e-mail para contato@angolabrasil.org.br com o assunto marcado:
       [Site · Patrocínio e cotas] Nome — Empresa
   - Guarda uma cópia em leads.jsonl FORA da pasta pública (para importar no CRM).
   - Se o CRM estiver configurado, encaminha o pedido para ele (CRM_WEBHOOK).
   Configuração opcional (fora do repositório, um nível acima de public_html):
     ccab-config.php  ->  <?php return ['crm_webhook'=>'https://...','crm_token'=>'...'];
   ===================================================================== */
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/* o domínio principal usa PHP 7.4, que não tem str_contains */
if (!function_exists('str_contains')) { function str_contains($h, $n) { return $n === '' || strpos($h, $n) !== false; } }

const DESTINO = 'contato@angolabrasil.org.br';

if ($_SERVER['REQUEST_METHOD'] === 'GET') { echo json_encode(['ok'=>true,'status'=>'online']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok'=>false]); exit; }

$raw = file_get_contents('php://input', false, null, 0, 20000);
$d = json_decode($raw, true);
if (!is_array($d)) { $d = $_POST; }
if (!is_array($d) || !$d) { http_response_code(400); echo json_encode(['ok'=>false,'erro'=>'vazio']); exit; }

/* anti-spam: campo isca e limite simples por IP */
if (!empty($d['website'])) { echo json_encode(['ok'=>true]); exit; }
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$tmp = sys_get_temp_dir().'/ccab_rl_'.md5($ip);
$now = time(); $hits = [];
if (is_file($tmp)) { $hits = array_filter(explode(',', (string)@file_get_contents($tmp)), fn($t)=>$now-(int)$t < 600); }
if (count($hits) >= 12) { http_response_code(429); echo json_encode(['ok'=>false,'erro'=>'limite']); exit; }
$hits[] = $now; @file_put_contents($tmp, implode(',', $hits));

/* limpeza */
$clean = [];
foreach ($d as $k => $v) {
  if (!is_scalar($v) && !is_null($v)) { $v = json_encode($v, JSON_UNESCAPED_UNICODE); }
  $k = preg_replace('/[^a-z0-9_]/i', '', (string)$k);
  if ($k === '') continue;
  $clean[$k] = mb_substr(trim(strip_tags((string)$v)), 0, 3000);
}
$email = $clean['email'] ?? '';
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { http_response_code(422); echo json_encode(['ok'=>false,'erro'=>'email']); exit; }

/* ASSUNTO: categoria do pedido para o CRM */
function assunto(array $c): string {
  $pag = strtolower($c['pagina'] ?? '');
  $txt = strtolower(($c['oferta'] ?? '').' '.($c['interesse'] ?? '').' '.($c['origem'] ?? '').' '.($c['tipo'] ?? ''));
  if (!empty($c['assunto'])) return $c['assunto'];
  if (str_contains($pag, '/caminter')) return 'CAMINTER';
  if (str_contains($pag, '/estrutura-360') || str_contains($txt, 'diagn')) return 'Diagnóstico';
  if (str_contains($pag, '/patrocinio') || str_contains($txt, 'patroc') || str_contains($txt, 'mídia kit') || str_contains($txt, 'midia kit')) return 'Patrocínio e cotas';
  if (str_contains($txt, 'anunci')) return 'Anunciar';
  if (str_contains($pag, '/podcast')) return 'Podcast Roda de Negrócios';
  if (str_contains($pag, '/afro-negrocio')) return 'Agência Afro Negrócio';
  if (str_contains($pag, '/academia') || str_contains($txt, 'curso') || str_contains($txt, 'mentoria')) return 'Academia';
  if (str_contains($txt, 'masterclass') || str_contains($txt, 'radar') || str_contains($txt, 'guia')) return 'Materiais e conteúdos';
  if (str_contains($txt, 'agenda') || str_contains($txt, 'evento') || str_contains($txt, 'missão') || str_contains($txt, 'missao')) return 'Eventos e missões';
  if (str_contains($txt, 'newsletter')) return 'Newsletter';
  if (str_contains($txt, 'associa')) return 'Associação';
  return 'Contato geral';
}
$clean['assunto'] = assunto($clean);
$clean['recebido_em'] = date('c');
$clean['ip'] = $ip;
$clean['id'] = bin2hex(random_bytes(6));

/* 1) cópia para o CRM (fora da pasta pública) */
$dir = dirname(__DIR__, 2).'/ccab-leads';
if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
if (is_dir($dir) && is_writable($dir)) {
  @file_put_contents($dir.'/leads.jsonl', json_encode($clean, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
}

/* 2) e-mail para contato@ */
$nome = $clean['nome'] ?? ($clean['name'] ?? '');
$emp  = $clean['empresa'] ?? '';
$subj = '[Site · '.$clean['assunto'].'] '.($nome ?: ($email ?: 'Novo contato')).($emp ? ' — '.$emp : '');
$ordem = ['assunto','nome','empresa','email','telefone','whatsapp','cargo','pais','segmento','setor','cota','interesse','oferta','objetivo','prazo','mensagem','pagina','recebido_em','id'];
$linhas = [];
foreach ($ordem as $k) { if (!empty($clean[$k])) $linhas[] = ucfirst(str_replace('_',' ',$k)).': '.$clean[$k]; }
foreach ($clean as $k => $v) { if ($v !== '' && !in_array($k, $ordem, true) && $k !== 'ip') $linhas[] = ucfirst(str_replace('_',' ',$k)).': '.$v; }
$host = preg_replace('/[^a-z0-9.-]/i', '', explode(':', $_SERVER['HTTP_HOST'] ?? 'angolabrasil.org.br')[0]);
$headers = [
  'From: =?UTF-8?B?'.base64_encode('Site da Câmara').'?= <no-reply@'.$host.'>',
  'Content-Type: text/plain; charset=UTF-8',
];
if ($email) { $headers[] = 'Reply-To: '.$email; }
$enviado = @mail(DESTINO, '=?UTF-8?B?'.base64_encode($subj).'?=', implode("\n", $linhas), implode("\r\n", $headers));

/* 3) encaminhar ao CRM, se configurado */
$cfgFile = dirname(__DIR__, 2).'/ccab-config.php';
$cfg = is_file($cfgFile) ? (include $cfgFile) : [];
$crm = false;
if (!empty($cfg['crm_webhook']) && function_exists('curl_init')) {
  $ch = curl_init($cfg['crm_webhook']);
  curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>6,
    CURLOPT_HTTPHEADER=>array_filter(['Content-Type: application/json', !empty($cfg['crm_token']) ? 'Authorization: Bearer '.$cfg['crm_token'] : null]),
    CURLOPT_POSTFIELDS=>json_encode($clean, JSON_UNESCAPED_UNICODE)]);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $crm = $code >= 200 && $code < 300;
}

if (!$enviado && !$crm) { http_response_code(502); echo json_encode(['ok'=>false,'erro'=>'envio']); exit; }
echo json_encode(['ok'=>true,'assunto'=>$clean['assunto'],'id'=>$clean['id']]);
