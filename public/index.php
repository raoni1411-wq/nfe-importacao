<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Crypto;
use App\Db;
use App\Emissor;

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
// Sessões ficam no volume persistente para o login sobreviver a reinícios e atualizações.
$sessDir = dirname(__DIR__) . '/data/sessions';
if (!is_dir($sessDir)) { @mkdir($sessDir, 0700, true); }
if (is_dir($sessDir) && is_writable($sessDir)) { session_save_path($sessDir); }
ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 7));
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 7, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_name('nfimp');
session_start();

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';

if (!str_starts_with($path, '/api/')) {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: blob:; worker-src 'self' blob:; connect-src 'self'");
    header('X-Frame-Options: DENY');
    readfile(__DIR__ . '/app.html');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function erro(string $msg, int $code = 400): never
{
    out(['erro' => $msg], $code);
}
function corpo(): array
{
    $j = json_decode(file_get_contents('php://input') ?: '[]', true);
    return is_array($j) ? $j : [];
}
function uid(): int
{
    if (empty($_SESSION['uid'])) {
        erro('Faça login.', 401);
    }
    return (int) $_SESSION['uid'];
}
function empresa(int $id, int $uid): array
{
    $e = Db::one('SELECT * FROM empresas WHERE id = ? AND usuario_id = ?', [$id, $uid]);
    if (!$e) {
        erro('Empresa não encontrada.', 404);
    }
    return $e;
}
function empresaPublica(array $e): array
{
    $d = json_decode($e['dados'], true) ?: [];
    $d['id'] = (string) $e['id'];
    $d['ambiente'] = (int) $e['ambiente'];
    $d['cert'] = $e['cert_titular'] ? ['titular' => $e['cert_titular'], 'validade' => $e['cert_validade']] : null;
    return $d;
}
function notaPublica(array $n): array
{
    return ['id' => (string) $n['id'], 'emp' => (string) $n['empresa_id'], 'serie' => $n['serie'], 'nNF' => $n['numero'], 'nDI' => $n['ndi'],
        'total' => (float) $n['total'], 'chave' => $n['chave'], 'status' => $n['status'], 'cstat' => $n['cstat'], 'xmotivo' => $n['xmotivo'],
        'protocolo' => $n['protocolo'], 'ambiente' => $n['ambiente'] !== null ? (int) $n['ambiente'] : null, 'data' => $n['criado_em']];
}

// Pedidos que mudam dados precisam vir do próprio app (proteção contra CSRF).
if ($method !== 'GET' && ($_SERVER['HTTP_X_NFIMP'] ?? '') !== '1') {
    erro('Pedido recusado.', 403);
}

$agora = date('c');
$seg = explode('/', trim(substr($path, 5), '/'));
$rota = $method . ' ' . preg_replace('/\d+/', ':id', implode('/', $seg));
$id = isset($seg[1]) && ctype_digit($seg[1]) ? (int) $seg[1] : 0;

try {
    switch ($rota) {
        case 'POST registrar':
            if (getenv('ALLOW_SIGNUP') === '0') {
                erro('Cadastro fechado. Peça acesso ao administrador.', 403);
            }
            $b = corpo();
            $email = strtolower(trim((string) ($b['email'] ?? '')));
            $nome = trim((string) ($b['nome'] ?? ''));
            $senha = (string) ($b['senha'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $nome === '' || strlen($senha) < 8) {
                erro('Informe nome, e-mail válido e senha com pelo menos 8 caracteres.');
            }
            if (Db::one('SELECT id FROM usuarios WHERE email = ?', [$email])) {
                erro('Este e-mail já tem cadastro.');
            }
            $novo = Db::insert('INSERT INTO usuarios (email, nome, senha_hash, criado_em) VALUES (?,?,?,?)', [$email, $nome, password_hash($senha, PASSWORD_DEFAULT), $agora]);
            session_regenerate_id(true);
            $_SESSION['uid'] = $novo;
            out(['id' => $novo, 'nome' => $nome, 'email' => $email]);

        case 'POST entrar':
            $b = corpo();
            $u = Db::one('SELECT * FROM usuarios WHERE email = ?', [strtolower(trim((string) ($b['email'] ?? '')))]);
            if (!$u || !password_verify((string) ($b['senha'] ?? ''), $u['senha_hash'])) {
                usleep(600000);
                erro('E-mail ou senha incorretos.', 401);
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            out(['id' => (int) $u['id'], 'nome' => $u['nome'], 'email' => $u['email']]);

        case 'POST sair':
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);

        case 'GET eu':
            $u = Db::one('SELECT id, nome, email FROM usuarios WHERE id = ?', [uid()]);
            $u ?: erro('Faça login.', 401);
            out($u);

        // ---------- empresas ----------
        case 'GET empresas':
            out(array_map('empresaPublica', Db::all('SELECT * FROM empresas WHERE usuario_id = ? ORDER BY id', [uid()])));

        case 'POST empresas':
        case 'POST empresas/:id':
            $u = uid();
            $b = corpo();
            $amb = (int) ($b['ambiente'] ?? 2) === 1 ? 1 : 2;
            unset($b['id'], $b['cert'], $b['ambiente']);
            $b['cnpj'] = preg_replace('/\D/', '', (string) ($b['cnpj'] ?? ''));
            if (strlen($b['cnpj']) !== 14 || trim((string) ($b['nome'] ?? '')) === '') {
                erro('Informe razão social e CNPJ.');
            }
            if ($id) {
                empresa($id, $u);
                Db::run('UPDATE empresas SET dados = ?, ambiente = ?, atualizado_em = ? WHERE id = ? AND usuario_id = ?', [json_encode($b, JSON_UNESCAPED_UNICODE), $amb, $agora, $id, $u]);
            } else {
                $id = Db::insert('INSERT INTO empresas (usuario_id, dados, ambiente, atualizado_em) VALUES (?,?,?,?)', [$u, json_encode($b, JSON_UNESCAPED_UNICODE), $amb, $agora]);
            }
            out(empresaPublica(empresa($id, $u)));

        case 'DELETE empresas/:id':
            $u = uid();
            empresa($id, $u);
            Db::run('DELETE FROM empresas WHERE id = ? AND usuario_id = ?', [$id, $u]);
            out(['ok' => true]);

        case 'POST empresas/:id/certificado':
            $u = uid();
            $e = empresa($id, $u);
            $f = $_FILES['pfx'] ?? null;
            $senha = (string) ($_POST['senha'] ?? '');
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 100000) {
                erro('Envie o arquivo .pfx do certificado A1.');
            }
            $pfx = file_get_contents($f['tmp_name']);
            try {
                $info = Emissor::lerCertificado($pfx, $senha);
            } catch (\Throwable $t) {
                erro('Não consegui abrir o certificado. Confira a senha e se o arquivo é um A1 (.pfx).');
            }
            $d = json_decode($e['dados'], true);
            if ($info['cnpj'] && substr($info['cnpj'], 0, 8) !== substr($d['cnpj'], 0, 8)) {
                erro('O certificado é de outro CNPJ (' . $info['cnpj'] . ').');
            }
            if ($info['vencido']) {
                erro('Este certificado está vencido.');
            }
            Db::run('UPDATE empresas SET cert_pfx = ?, cert_senha = ?, cert_titular = ?, cert_validade = ?, atualizado_em = ? WHERE id = ?',
                [base64_encode(Crypto::seal($pfx)), base64_encode(Crypto::seal($senha)), $info['titular'], $info['validade'], $agora, $id]);
            out(empresaPublica(empresa($id, $u)));

        case 'GET empresas/:id/sefaz':
            out(Emissor::statusServico(empresa($id, uid())));

        // ---------- código IBGE do município (para cMun/cMunFG) ----------
        case 'GET ibge':
            uid();
            $uf = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($_GET['uf'] ?? '')));
            $mun = (string) ($_GET['mun'] ?? '');
            if (strlen($uf) !== 2 || trim($mun) === '') {
                erro('Informe UF e município.');
            }
            $norm = function (string $t): string {
                $t = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t) ?: $t;
                return trim(preg_replace('/[^A-Z0-9]+/', ' ', strtoupper($t)));
            };
            $cache = dirname(__DIR__) . '/data/ibge-' . $uf . '.json';
            $lista = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
            if (!$lista) {
                $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "Accept: application/json\r\n"]]);
                $raw = @file_get_contents('https://servicodados.ibge.gov.br/api/v1/localidades/estados/' . $uf . '/municipios', false, $ctx);
                $lista = $raw ? json_decode($raw, true) : null;
                if (!$lista) {
                    erro('Não consegui consultar o IBGE agora. Digite o código do município.', 502);
                }
                $lista = array_map(fn($m) => ['id' => (string) $m['id'], 'nome' => $m['nome']], $lista);
                @file_put_contents($cache, json_encode($lista, JSON_UNESCAPED_UNICODE));
            }
            $alvo = $norm($mun);
            foreach ($lista as $m) {
                if ($norm($m['nome']) === $alvo) {
                    out(['cmun' => $m['id'], 'nome' => $m['nome']]);
                }
            }
            erro('Município não encontrado no IBGE para ' . $uf . '. Confira o nome ou digite o código.', 404);

        // ---------- transportadoras ----------
        case 'GET transportadoras':
            out(array_map(fn($t) => (json_decode($t['dados'], true) ?: []) + ['id' => (string) $t['id']], Db::all('SELECT * FROM transportadoras WHERE usuario_id = ? ORDER BY id', [uid()])));

        case 'POST transportadoras':
        case 'POST transportadoras/:id':
            $u = uid();
            $b = corpo();
            unset($b['id']);
            if ($id && Db::one('SELECT id FROM transportadoras WHERE id = ? AND usuario_id = ?', [$id, $u])) {
                Db::run('UPDATE transportadoras SET dados = ? WHERE id = ?', [json_encode($b, JSON_UNESCAPED_UNICODE), $id]);
            } else {
                $id = Db::insert('INSERT INTO transportadoras (usuario_id, dados) VALUES (?,?)', [$u, json_encode($b, JSON_UNESCAPED_UNICODE)]);
            }
            out($b + ['id' => (string) $id]);

        // ---------- notas ----------
        case 'GET notas':
            out(array_map('notaPublica', Db::all('SELECT * FROM notas WHERE usuario_id = ? ORDER BY id DESC', [uid()])));

        case 'POST notas':
            $u = uid();
            $b = corpo();
            $e = empresa((int) ($b['emp'] ?? 0), $u);
            $xml = (string) ($b['xml'] ?? '');
            if ($xml === '' || strlen($xml) > 3000000) {
                erro('XML da nota ausente.');
            }
            $estado = isset($b['estado']) ? json_encode($b['estado'], JSON_UNESCAPED_UNICODE) : null;
            if ($estado !== null && strlen($estado) > 5000000) {
                $estado = null;
            }
            $nid = Db::insert('INSERT INTO notas (usuario_id, empresa_id, serie, numero, ndi, total, xml, estado, criado_em, atualizado_em) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$u, $e['id'], (string) ($b['serie'] ?? ''), (string) ($b['nNF'] ?? ''), (string) ($b['nDI'] ?? ''), (float) ($b['total'] ?? 0), $xml, $estado, $agora, $agora]);
            out(notaPublica(Db::one('SELECT * FROM notas WHERE id = ?', [$nid])));

        case 'POST notas/:id':
            // Corrigir um rascunho (ou nota rejeitada) antes de transmitir de novo.
            $u = uid();
            $n = Db::one('SELECT * FROM notas WHERE id = ? AND usuario_id = ?', [$id, $u]) ?: erro('Nota não encontrada.', 404);
            if ($n['status'] === 'autorizada') {
                erro('Nota autorizada não pode ser alterada; use carta de correção ou cancelamento.');
            }
            $b = corpo();
            $e = empresa((int) ($b['emp'] ?? $n['empresa_id']), $u);
            $xml = (string) ($b['xml'] ?? '');
            if ($xml === '' || strlen($xml) > 3000000) {
                erro('XML da nota ausente.');
            }
            $estado = isset($b['estado']) ? json_encode($b['estado'], JSON_UNESCAPED_UNICODE) : $n['estado'];
            Db::run("UPDATE notas SET empresa_id = ?, serie = ?, numero = ?, ndi = ?, total = ?, xml = ?, estado = ?, status = 'rascunho', cstat = NULL, xmotivo = NULL, atualizado_em = ? WHERE id = ?",
                [$e['id'], (string) ($b['serie'] ?? ''), (string) ($b['nNF'] ?? ''), (string) ($b['nDI'] ?? ''), (float) ($b['total'] ?? 0), $xml, $estado, $agora, $id]);
            out(notaPublica(Db::one('SELECT * FROM notas WHERE id = ?', [$id])));

        case 'GET notas/:id/estado':
            $n = Db::one('SELECT estado, status FROM notas WHERE id = ? AND usuario_id = ?', [$id, uid()]) ?: erro('Nota não encontrada.', 404);
            out(['estado' => $n['estado'] ? json_decode($n['estado'], true) : null, 'status' => $n['status']]);

        case 'GET notas/:id/previa':
            $u = uid();
            $n = Db::one('SELECT * FROM notas WHERE id = ? AND usuario_id = ?', [$id, $u]) ?: erro('Nota não encontrada.', 404);
            $e = empresa((int) $n['empresa_id'], $u);
            $pdf = Emissor::previa($n['xml'], $e);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="previa-nota-' . $n['numero'] . '.pdf"');
            echo $pdf;
            exit;

        case 'DELETE notas/:id':
            $u = uid();
            Db::run("DELETE FROM notas WHERE id = ? AND usuario_id = ? AND status <> 'autorizada'", [$id, $u]) ?: erro('Nota autorizada não pode ser apagada; use o cancelamento.');
            out(['ok' => true]);

        case 'POST notas/:id/emitir':
            $u = uid();
            $n = Db::one('SELECT * FROM notas WHERE id = ? AND usuario_id = ?', [$id, $u]) ?: erro('Nota não encontrada.', 404);
            if ($n['status'] === 'autorizada') {
                erro('Esta nota já foi autorizada.');
            }
            $e = empresa((int) $n['empresa_id'], $u);
            $prep = Emissor::preparar($n['xml'], $e);
            $r = Emissor::transmitir($prep['xml'], $e);
            $status = $r['autorizado'] ? 'autorizada' : 'rejeitada';
            Db::run('UPDATE notas SET status = ?, cstat = ?, xmotivo = ?, protocolo = ?, chave = ?, ambiente = ?, xml_autorizado = ?, atualizado_em = ? WHERE id = ?',
                [$status, $r['cstat'], $r['xmotivo'], $r['protocolo'], $prep['chave'], (int) $e['ambiente'], $r['autorizado'] ?? $r['assinado'], $agora, $id]);
            if ($r['autorizado']) {
                $d = json_decode($e['dados'], true);
                if ((int) ($d['num'] ?? 0) <= (int) $prep['numero']) {
                    $d['num'] = (string) ((int) $prep['numero'] + 1);
                    Db::run('UPDATE empresas SET dados = ? WHERE id = ?', [json_encode($d, JSON_UNESCAPED_UNICODE), $e['id']]);
                }
            }
            out(notaPublica(Db::one('SELECT * FROM notas WHERE id = ?', [$id])));

        case 'GET notas/:id/xml':
            $n = Db::one('SELECT * FROM notas WHERE id = ? AND usuario_id = ?', [$id, uid()]) ?: erro('Nota não encontrada.', 404);
            header('Content-Type: application/xml; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . ($n['chave'] ?: 'nota-' . $n['id']) . '.xml"');
            echo $n['xml_autorizado'] ?: $n['xml'];
            exit;

        case 'GET notas/:id/danfe':
            $n = Db::one('SELECT * FROM notas WHERE id = ? AND usuario_id = ?', [$id, uid()]) ?: erro('Nota não encontrada.', 404);
            if ($n['status'] !== 'autorizada') {
                erro('O DANFE sai depois que a nota é autorizada.');
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $n['chave'] . '.pdf"');
            echo Emissor::danfe($n['xml_autorizado']);
            exit;
    }
    erro('Rota não encontrada.', 404);
} catch (\Throwable $t) {
    error_log((string) $t);
    erro($t->getMessage(), 500);
}
