<?php
namespace App;

use NFePHP\Common\Certificate;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;

/** Assina, valida no schema e transmite a NF-e à SEFAZ da UF da empresa. */
final class Emissor
{
    private const UF = ['AC'=>12,'AL'=>27,'AM'=>13,'AP'=>16,'BA'=>29,'CE'=>23,'DF'=>53,'ES'=>32,'GO'=>52,'MA'=>21,'MG'=>31,'MS'=>50,'MT'=>51,'PA'=>15,'PB'=>25,'PE'=>26,'PI'=>22,'PR'=>41,'RJ'=>33,'RN'=>24,'RO'=>11,'RR'=>14,'RS'=>43,'SC'=>42,'SE'=>28,'SP'=>35,'TO'=>17];
    public const HOMOLOG_NOME = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

    /** Lê e confere um .pfx; devolve titular e validade. */
    public static function lerCertificado(string $pfx, string $senha): array
    {
        $cert = Certificate::readPfx($pfx, $senha);
        return [
            'titular' => $cert->getCompanyName(),
            'cnpj' => $cert->getCnpj() ?: '',
            'validade' => $cert->getValidTo()->format('Y-m-d'),
            'vencido' => $cert->isExpired(),
        ];
    }

    public static function tools(array $empresa): Tools
    {
        if (empty($empresa['cert_pfx'])) {
            throw new \RuntimeException('Envie o certificado A1 da empresa antes de emitir.');
        }
        $d = json_decode($empresa['dados'], true);
        $cert = Certificate::readPfx(Crypto::open(base64_decode($empresa['cert_pfx'])), Crypto::open(base64_decode($empresa['cert_senha'])));
        if ($cert->isExpired()) {
            throw new \RuntimeException('O certificado digital desta empresa está vencido.');
        }
        $cfg = [
            'atualizacao' => date('Y-m-d H:i:s'),
            'tpAmb' => (int) $empresa['ambiente'],
            'razaosocial' => $d['nome'] ?? '',
            'siglaUF' => $d['uf'] ?? 'SP',
            'cnpj' => preg_replace('/\D/', '', $d['cnpj'] ?? ''),
            'schemes' => 'PL_010g',
            'versao' => '4.00',
        ];
        $tools = new Tools(json_encode($cfg), $cert);
        $tools->model('55');
        return $tools;
    }

    /** Ajusta o XML vindo da tela: ambiente, chave de acesso, data e regras de homologação. */
    public static function preparar(string $xml, array $empresa): array
    {
        $d = json_decode($empresa['dados'], true);
        $cnpj = preg_replace('/\D/', '', $d['cnpj'] ?? '');
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!@$dom->loadXML($xml)) {
            throw new \RuntimeException('XML da nota inválido.');
        }
        $ns = 'http://www.portalfiscal.inf.br/nfe';
        $g = fn(string $tag) => $dom->getElementsByTagNameNS($ns, $tag)->item(0);
        $emit = $g('emit');
        $cnpjXml = $emit ? $emit->getElementsByTagNameNS($ns, 'CNPJ')->item(0)?->nodeValue : '';
        if ($cnpjXml !== $cnpj) {
            throw new \RuntimeException('O CNPJ do emitente no XML não é o da empresa selecionada.');
        }
        $amb = (string) (int) $empresa['ambiente'];
        $g('tpAmb')->nodeValue = $amb;
        $tz = new \DateTimeZone('America/Sao_Paulo');
        $agora = (new \DateTime('now', $tz))->format('Y-m-d\TH:i:sP');
        $g('dhEmi')->nodeValue = $agora;
        if ($g('dhSaiEnt')) {
            $g('dhSaiEnt')->nodeValue = $agora;
        }
        if ($amb === '2') {
            $dest = $g('dest');
            $dest->getElementsByTagNameNS($ns, 'xNome')->item(0)->nodeValue = self::HOMOLOG_NOME;
        }
        $uf = $d['uf'] ?? 'SP';
        $cUF = (string) (self::UF[$uf] ?? 35);
        $g('cUF')->nodeValue = $cUF;
        $serie = $g('serie')->nodeValue;
        $nNF = $g('nNF')->nodeValue;
        $cNF = str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $g('cNF')->nodeValue = $cNF;
        $tpEmis = $g('tpEmis')->nodeValue;
        $base = $cUF . (new \DateTime('now', $tz))->format('ym') . str_pad($cnpj, 14, '0', STR_PAD_LEFT) . '55'
            . str_pad($serie, 3, '0', STR_PAD_LEFT) . str_pad($nNF, 9, '0', STR_PAD_LEFT) . $tpEmis . $cNF;
        $s = 0; $p = 2;
        for ($i = strlen($base) - 1; $i >= 0; $i--) {
            $s += (int) $base[$i] * $p;
            $p = $p === 9 ? 2 : $p + 1;
        }
        $r = $s % 11;
        $dv = $r < 2 ? 0 : 11 - $r;
        $chave = $base . $dv;
        $g('cDV')->nodeValue = (string) $dv;
        $g('infNFe')->setAttribute('Id', 'NFe' . $chave);
        return ['xml' => $dom->saveXML($dom->documentElement), 'chave' => $chave, 'serie' => $serie, 'numero' => $nNF];
    }

    /** Assina e transmite em modo síncrono. Devolve status e, se autorizada, o XML com protocolo. */
    public static function transmitir(string $xml, array $empresa): array
    {
        $tools = self::tools($empresa);
        $assinado = $tools->signNFe($xml);
        $lote = str_pad((string) random_int(1, 999999999), 15, '0', STR_PAD_LEFT);
        $resp = $tools->sefazEnviaLote([$assinado], $lote, 1);
        $st = (new Standardize())->toStd($resp);
        $out = ['cstat' => (string) $st->cStat, 'xmotivo' => (string) $st->xMotivo, 'protocolo' => null, 'autorizado' => null, 'assinado' => $assinado];
        if ($st->cStat == 104 && isset($st->protNFe->infProt)) {
            $ip = $st->protNFe->infProt;
            $out['cstat'] = (string) $ip->cStat;
            $out['xmotivo'] = (string) $ip->xMotivo;
            if (in_array((int) $ip->cStat, [100, 150], true)) {
                $out['protocolo'] = (string) $ip->nProt;
                $out['autorizado'] = Complements::toAuthorize($assinado, $resp);
            }
        } elseif ($st->cStat == 103 && isset($st->infRec->nRec)) {
            sleep(3);
            $r2 = $tools->sefazConsultaRecibo((string) $st->infRec->nRec);
            $s2 = (new Standardize())->toStd($r2);
            if (isset($s2->protNFe->infProt)) {
                $ip = $s2->protNFe->infProt;
                $out['cstat'] = (string) $ip->cStat;
                $out['xmotivo'] = (string) $ip->xMotivo;
                if (in_array((int) $ip->cStat, [100, 150], true)) {
                    $out['protocolo'] = (string) $ip->nProt;
                    $out['autorizado'] = Complements::toAuthorize($assinado, $r2);
                }
            } else {
                $out['cstat'] = (string) $s2->cStat;
                $out['xmotivo'] = (string) $s2->xMotivo;
            }
        }
        return $out;
    }

    public static function statusServico(array $empresa): array
    {
        $tools = self::tools($empresa);
        $st = (new Standardize())->toStd($tools->sefazStatus());
        return ['cstat' => (string) $st->cStat, 'xmotivo' => (string) $st->xMotivo];
    }

    /** DANFE de conferência: nota sem assinatura e sem protocolo, sempre com a marca "sem valor fiscal". */
    public static function previa(string $xml, array $empresa): string
    {
        $prep = self::preparar($xml, $empresa);
        $dom = new \DOMDocument();
        $dom->loadXML($prep['xml']);
        $dom->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'tpAmb')->item(0)->nodeValue = '2';
        return self::danfe($dom->saveXML($dom->documentElement));
    }

    public static function danfe(string $xmlAutorizado): string
    {
        $danfe = new \NFePHP\DA\NFe\Danfe($xmlAutorizado);
        $danfe->debugMode(false);
        // Na importação o PIS e a COFINS pagos na DI aparecem no quadro de cálculo do imposto.
        $danfe->exibirPIS = true;
        $danfe->exibirIcmsInterestadual = false;
        $danfe->creditsIntegratorFooter('');
        return $danfe->render();
    }
}
