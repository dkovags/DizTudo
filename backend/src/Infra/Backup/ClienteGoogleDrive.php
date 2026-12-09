<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/**
 * Google Drive como destino de backup (API v3, escopo drive.file: o app só enxerga os arquivos que ele mesmo criou).
 * Caminhos como "DizTudo/Editais/Cebraspe/2024 - STJ/edital.pdf": as pastas são criadas na hora e lembradas no processo.
 * Cada envio é conferido pelo MD5 que o Drive devolve; com a trava ligada, a cópia fica só leitura (só o dono destrava). Arquivos de até 5 MB vão em paralelo (upload multipart); os
 * maiores, um por vez (upload retomável).
 */
final class ClienteGoogleDrive implements DestinoBackup
{
    public const ESCOPO = 'https://www.googleapis.com/auth/drive.file';
    private const API = 'https://www.googleapis.com/drive/v3';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const PASTA = 'application/vnd.google-apps.folder';
    private const PEQUENO = 5 * 1024 * 1024;

    private ?string $acesso = null;
    private int $expira = 0;
    /** @var array<string, string> caminho da pasta => id */
    private array $pastas = [];
    /** @var array<string, array<string, string>> id da pasta => nome => id do arquivo */
    private array $conteudo = [];
    /** @var array<string, true> caminhos travados no último enviarVarios */
    private array $travados = [];

    /** $travar: as cópias de PDF ficam só leitura no Drive (os backups dos dados, que a retenção apaga, não) */
    public function __construct(private readonly string $clienteId, private readonly string $segredo, private readonly string $refreshToken,
        private bool $travar = false)
    {
    }

    public function comTrava(bool $travar = true): self
    {
        $c = clone $this;
        $c->travar = $travar;
        return $c;
    }

    public function nome(): string
    {
        return 'gdrive';
    }

    public static function urlAutorizacao(string $clienteId, string $retorno, string $estado): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $clienteId, 'redirect_uri' => $retorno,
            'response_type' => 'code', 'scope' => self::ESCOPO, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $estado]);
    }

    /** Troca o código da autorização pelo refresh token. */
    public static function trocarCodigo(string $clienteId, string $segredo, string $codigo, string $retorno): string
    {
        $r = self::formulario('https://oauth2.googleapis.com/token', ['code' => $codigo, 'client_id' => $clienteId, 'client_secret' => $segredo,
            'redirect_uri' => $retorno, 'grant_type' => 'authorization_code']);
        if (empty($r['refresh_token'])) throw new ErroBackup('o Google não devolveu o refresh token: ' . mb_substr(json_encode($r), 0, 200), true);
        return (string)$r['refresh_token'];
    }

    public function enviar(string $caminho, string $corpo): void
    {
        $r = $this->enviarVarios([$caminho => $corpo], 1);
        $erro = array_key_exists($caminho, $r) ? $r[$caminho] : 'sem resposta';   // null = enviado (?? trataria como ausente)
        if ($erro !== null) throw new ErroBackup($erro);
    }

    public function enviarVarios(array $arquivos, int $simultaneos = 6): array
    {
        $r = [];
        $pequenos = [];
        $this->travados = [];
        foreach ($arquivos as $caminho => $corpo) {
            [$pasta, $nome] = self::separar((string)$caminho);
            $pid = $this->pasta($pasta);
            $existente = $this->listarId($pid)[$nome] ?? null;
            // cópia travada não aceita conteúdo novo: destrava antes de substituir (a nova volta travada)
            if ($existente !== null && $this->travar) { try { $this->restringir($existente, false); } catch (ErroBackup $e) { if ($e->parar) throw $e; } }
            if (strlen($corpo) > self::PEQUENO) {
                $r[$caminho] = $this->grandeUm($pid, $nome, $existente, $corpo);
                continue;
            }
            $pequenos[$caminho] = [$pid, $nome, $existente, $corpo];
        }
        foreach (array_chunk($pequenos, max(1, $simultaneos), true) as $lote) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($lote as $caminho => [$pid, $nome, $existente, $corpo]) {
                $h = $this->pedidoPequeno($pid, $nome, $existente, $corpo);
                curl_multi_add_handle($mh, $h);
                $hs[$caminho] = $h;
            }
            do { $st = curl_multi_exec($mh, $ativos); if ($ativos) curl_multi_select($mh, 1.0); } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $caminho => $h) {
                [$pid, $nome, , $corpo] = $lote[$caminho];
                $r[$caminho] = $this->conferir((int)curl_getinfo($h, CURLINFO_RESPONSE_CODE), (string)curl_multi_getcontent($h), $corpo, $pid, $nome, curl_error($h));
                curl_multi_remove_handle($mh, $h);
            }
            curl_multi_close($mh);
        }
        // trava contra edição o que foi enviado (falha na trava não desfaz o envio: a conferência tenta de novo)
        if ($this->travar) {
            $ids = [];
            foreach ($r as $caminho => $erro) {
                if ($erro !== null) continue;
                [$pasta, $nome] = self::separar((string)$caminho);
                $id = $this->conteudo[$this->pastas[trim($pasta, '/')] ?? ''][$nome] ?? null;
                if ($id !== null) $ids[(string)$caminho] = $id;
            }
            foreach ($this->travarVarios(array_values($ids), $simultaneos) as $id => $erro) {
                if ($erro === null) $this->travados[(string)array_search($id, $ids, true)] = true;
            }
        }
        return $r;
    }

    /** Se a cópia do caminho ficou travada no último enviarVarios. */
    public function travado(string $caminho): bool
    {
        return isset($this->travados[$caminho]);
    }

    /**
     * Todos os arquivos que o app criou no Drive (escopo drive.file), com o caminho a partir da pasta mais alta.
     * @return array<string, array{id:string, tamanho:int, md5:?string, travado:bool}> caminho => dados
     */
    public function inventario(string $raiz = ''): array
    {
        $pastas = [];
        $arquivos = [];
        $pagina = null;
        do {
            $j = $this->json('GET', self::API . '/files?' . http_build_query(['q' => 'trashed = false', 'pageSize' => 1000, 'pageToken' => $pagina, 'spaces' => 'drive',
                'fields' => 'nextPageToken,files(id,name,parents,mimeType,size,md5Checksum,contentRestrictions)']));
            foreach ($j['files'] ?? [] as $f) {
                $pai = (string)($f['parents'][0] ?? '');
                if (($f['mimeType'] ?? '') === self::PASTA) $pastas[(string)$f['id']] = [(string)$f['name'], $pai];
                else $arquivos[] = $f + ['pai' => $pai];
            }
            $pagina = $j['nextPageToken'] ?? null;
        } while ($pagina);
        $caminhoPasta = function (string $id) use (&$caminhoPasta, &$pastas, &$cache): string {
            if (isset($cache[$id])) return $cache[$id];
            if (!isset($pastas[$id])) return $cache[$id] = '';
            [$nome, $pai] = $pastas[$id];
            $acima = $pai !== $id ? $caminhoPasta($pai) : '';
            return $cache[$id] = ($acima === '' ? $nome : "$acima/$nome");
        };
        $cache = [];
        $raiz = trim($raiz, '/');
        $r = [];
        foreach ($arquivos as $f) {
            $c = ltrim($caminhoPasta($f['pai']) . '/' . $f['name'], '/');
            if ($raiz !== '' && !str_starts_with($c, "$raiz/")) continue;
            $travado = false;
            foreach ($f['contentRestrictions'] ?? [] as $cr) if (!empty($cr['readOnly'])) $travado = true;
            $r[$c] ??= ['id' => (string)$f['id'], 'tamanho' => (int)($f['size'] ?? 0), 'md5' => $f['md5Checksum'] ?? null, 'travado' => $travado];
        }
        return $r;
    }

    /**
     * Trava (ou destrava) vários arquivos contra edição, em paralelo.
     * @param list<string> $ids
     * @return array<string, ?string> id => null (feito) ou o erro
     */
    public function travarVarios(array $ids, int $simultaneos = 6, bool $travar = true): array
    {
        $r = [];
        foreach (array_chunk(array_values(array_unique($ids)), max(1, $simultaneos)) as $grupo) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($grupo as $id) {
                $h = curl_init(self::API . '/files/' . rawurlencode($id) . '?fields=id');
                curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                    CURLOPT_POSTFIELDS => json_encode(['contentRestrictions' => [self::restricao($travar)]], JSON_UNESCAPED_UNICODE),
                    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token(), 'Content-Type: application/json']]);
                curl_multi_add_handle($mh, $h);
                $hs[$id] = $h;
            }
            do { $st = curl_multi_exec($mh, $ativos); if ($ativos) curl_multi_select($mh, 1.0); } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $id => $h) {
                $codigo = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
                $r[$id] = $codigo >= 200 && $codigo < 300 ? null : $this->erroHttp($codigo, (string)curl_multi_getcontent($h), curl_error($h));
                curl_multi_remove_handle($mh, $h);
            }
            curl_multi_close($mh);
        }
        return $r;
    }

    private function restringir(string $id, bool $travar): void
    {
        $this->json('PATCH', self::API . '/files/' . rawurlencode($id) . '?fields=id', ['contentRestrictions' => [self::restricao($travar)]]);
    }

    /** Só leitura, e só o dono do arquivo destrava. */
    private static function restricao(bool $travar): array
    {
        return $travar ? ['readOnly' => true, 'ownerRestricted' => true, 'reason' => 'Cópia de segurança do DizTudo: não editar']
            : ['readOnly' => false];
    }

    public function mover(string $de, string $para): bool
    {
        [$pDe, $nDe] = self::separar($de);
        [$pPara, $nPara] = self::separar($para);
        $idDe = $this->pasta($pDe);
        $arq = $this->listarId($idDe)[$nDe] ?? null;
        if ($arq === null) return false;
        $idPara = $this->pasta($pPara);
        $this->json('PATCH', self::API . "/files/$arq?" . http_build_query(['addParents' => $idPara, 'removeParents' => $idDe, 'fields' => 'id']), ['name' => $nPara]);
        unset($this->conteudo[$idDe][$nDe]);
        $this->conteudo[$idPara][$nPara] = $arq;
        return true;
    }

    /** Conteúdo de um arquivo, sem criar pastas no caminho (restauração). */
    public function baixar(string $caminho): string
    {
        $id = null;
        $pid = 'root';
        $partes = explode('/', trim($caminho, '/'));
        $nome = array_pop($partes);
        foreach ($partes as $p) {
            $pid = $this->listarId($pid, true)[$p] ?? throw new ErroBackup("pasta não encontrada no Drive: $p");
        }
        $id = $this->listarId($pid)[$nome] ?? throw new ErroBackup("arquivo não encontrado no Drive: $caminho");
        for ($tentativa = 0; ; $tentativa++) {
            $h = curl_init(self::API . "/files/$id?alt=media");
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token()]]);
            $corpo = (string)curl_exec($h);
            $codigo = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            if ($codigo === 200) return $corpo;
            if ($tentativa >= 3) throw new ErroBackup($this->erroHttp($codigo, $corpo, curl_error($h)));
            sleep(2 ** $tentativa);
        }
    }

    /** Nomes dos arquivos dentro de uma pasta, sem criá-la. @return list<string> */
    public function listarSemCriar(string $pasta): array
    {
        $pid = 'root';
        foreach (array_filter(explode('/', trim($pasta, '/'))) as $p) $pid = $this->listarId($pid, true)[$p] ?? throw new ErroBackup("pasta não encontrada no Drive: $p");
        return array_keys($this->listarId($pid));
    }

    /** Nomes dos arquivos e pastas dentro de uma pasta (para a retenção). @return list<string> */
    public function listar(string $pasta): array
    {
        return array_keys($this->listarId($this->pasta(trim($pasta, '/'))));
    }

    /** Põe na lixeira do Drive (o Drive guarda por 30 dias). */
    public function lixeira(string $caminho): bool
    {
        [$pasta, $nome] = self::separar($caminho);
        $pid = $this->pasta($pasta);
        $id = $this->listarId($pid)[$nome] ?? null;
        if ($id === null) return false;
        $this->json('PATCH', self::API . "/files/$id?fields=id", ['trashed' => true]);
        unset($this->conteudo[$pid][$nome]);
        return true;
    }

    private function pasta(string $caminho): string
    {
        $caminho = trim($caminho, '/');
        if ($caminho === '') return 'root';
        if (isset($this->pastas[$caminho])) return $this->pastas[$caminho];
        [$pai, $nome] = self::separar($caminho);
        $pid = $this->pasta($pai);
        $id = $this->listarId($pid, true)[$nome] ?? null;
        if ($id === null) {
            $id = (string)$this->json('POST', self::API . '/files?fields=id', ['name' => $nome, 'mimeType' => self::PASTA, 'parents' => [$pid]])['id'];
            if (isset($this->conteudo[$pid])) $this->conteudo[$pid][$nome] = $id;
        }
        return $this->pastas[$caminho] = $id;
    }

    /** @return array<string, string> nome => id (não apagados) */
    private function listarId(string $pid, bool $soPastas = false): array
    {
        if (!$soPastas && isset($this->conteudo[$pid])) return $this->conteudo[$pid];
        $q = "'" . addslashes($pid) . "' in parents and trashed = false" . ($soPastas ? " and mimeType = '" . self::PASTA . "'" : '');
        $r = [];
        $pagina = null;
        do {
            $j = $this->json('GET', self::API . '/files?' . http_build_query(['q' => $q, 'fields' => 'nextPageToken,files(id,name)', 'pageSize' => 1000,
                'pageToken' => $pagina, 'spaces' => 'drive']));
            foreach ($j['files'] ?? [] as $f) $r[(string)$f['name']] ??= (string)$f['id'];
            $pagina = $j['nextPageToken'] ?? null;
        } while ($pagina);
        if (!$soPastas) $this->conteudo[$pid] = $r;
        return $r;
    }

    private function pedidoPequeno(string $pid, string $nome, ?string $existente, string $corpo): \CurlHandle
    {
        $limite = 'dz' . bin2hex(random_bytes(8));
        $meta = $existente ? new \stdClass() : ['name' => $nome, 'parents' => [$pid]];
        $dados = "--$limite\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode($meta) . "\r\n--$limite\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n" . $corpo . "\r\n--$limite--";
        $url = $existente ? self::UPLOAD . "/$existente?uploadType=multipart&fields=id,md5Checksum" : self::UPLOAD . '?uploadType=multipart&fields=id,md5Checksum';
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $existente ? 'PATCH' : 'POST', CURLOPT_POSTFIELDS => $dados, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token(), "Content-Type: multipart/related; boundary=$limite"]]);
        return $h;
    }

    private function grandeUm(string $pid, string $nome, ?string $existente, string $corpo): ?string
    {
        $h = curl_init($existente ? self::UPLOAD . "/$existente?uploadType=resumable" : self::UPLOAD . '?uploadType=resumable');
        $cab = [];
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $existente ? 'PATCH' : 'POST', CURLOPT_POSTFIELDS => json_encode($existente ? new \stdClass() : ['name' => $nome, 'parents' => [$pid]]),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token(),
                'Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Length: ' . strlen($corpo)],
            CURLOPT_HEADERFUNCTION => function ($c, $linha) use (&$cab) { if (stripos($linha, 'location:') === 0) $cab['location'] = trim(substr($linha, 9)); return strlen($linha); }]);
        $resp = (string)curl_exec($h);
        $codigo = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        if ($codigo !== 200 || empty($cab['location'])) return $this->erroHttp($codigo, $resp, curl_error($h));
        $h = curl_init($cab['location']);
        curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $corpo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 900]);
        $resp = (string)curl_exec($h);
        $r = $this->conferir((int)curl_getinfo($h, CURLINFO_RESPONSE_CODE), $resp, $corpo, $pid, $nome, curl_error($h));
        if ($r === null) {
            $j = json_decode($resp, true);
            if (empty($j['md5Checksum'])) {   // a resposta do PUT nem sempre traz o MD5: pede de novo
                $m = $this->json('GET', self::API . '/files/' . $j['id'] . '?fields=md5Checksum');
                if (($m['md5Checksum'] ?? '') !== md5($corpo)) return 'MD5 diferente depois do envio';
            }
        }
        return $r;
    }

    private function conferir(int $codigo, string $resp, string $corpo, string $pid, string $nome, string $erroCurl): ?string
    {
        if ($codigo < 200 || $codigo >= 300) return $this->erroHttp($codigo, $resp, $erroCurl);
        $j = json_decode($resp, true);
        if (!is_array($j) || empty($j['id'])) return 'resposta inesperada do Drive';
        if (!empty($j['md5Checksum']) && $j['md5Checksum'] !== md5($corpo)) return 'MD5 diferente depois do envio';
        $this->conteudo[$pid][$nome] = (string)$j['id'];
        return null;
    }

    private function erroHttp(int $codigo, string $resp, string $erroCurl): string
    {
        $msg = (string)(json_decode($resp, true)['error']['message'] ?? mb_substr(trim($resp), 0, 200));
        if ($codigo === 0) return "sem resposta do Drive: $erroCurl";
        if ($codigo === 403 && str_contains($resp, 'storageQuotaExceeded')) throw new ErroBackup('Drive sem espaço', true);
        if ($codigo === 401) { $this->acesso = null; }
        return "HTTP $codigo: $msg";
    }

    private function json(string $metodo, string $url, ?array $corpo = null): array
    {
        for ($tentativa = 0; ; $tentativa++) {
            $h = curl_init($url);
            curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $this->token()], $corpo !== null ? ['Content-Type: application/json'] : [])]
                + ($corpo !== null ? [CURLOPT_POSTFIELDS => json_encode($corpo, JSON_UNESCAPED_UNICODE)] : []));
            $resp = (string)curl_exec($h);
            $codigo = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
            if ($codigo >= 200 && $codigo < 300) return json_decode($resp, true) ?: [];
            $msg = $this->erroHttp($codigo, $resp, curl_error($h));
            if ($tentativa < 2 && ($codigo === 401 || $codigo === 429 || $codigo >= 500 || $codigo === 0)) { usleep(800_000 * ($tentativa + 1)); continue; }
            throw new ErroBackup("Drive: $msg", $codigo === 401 || $codigo === 403);
        }
    }

    private function token(): string
    {
        if ($this->acesso !== null && time() < $this->expira - 60) return $this->acesso;
        $r = self::formulario('https://oauth2.googleapis.com/token', ['client_id' => $this->clienteId, 'client_secret' => $this->segredo,
            'refresh_token' => $this->refreshToken, 'grant_type' => 'refresh_token']);
        if (empty($r['access_token'])) throw new ErroBackup('autorização do Google recusada (autorize de novo em /backup/gdrive/autorizar)', true);
        $this->expira = time() + (int)($r['expires_in'] ?? 3600);
        return $this->acesso = (string)$r['access_token'];
    }

    private static function formulario(string $url, array $campos): array
    {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($campos), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $resp = (string)curl_exec($h);
        return json_decode($resp, true) ?: ['erro' => mb_substr($resp, 0, 200)];
    }

    /** @return array{0:string, 1:string} pasta, nome */
    private static function separar(string $caminho): array
    {
        $caminho = trim($caminho, '/');
        $i = strrpos($caminho, '/');
        return $i === false ? ['', $caminho] : [substr($caminho, 0, $i), substr($caminho, $i + 1)];
    }
}
