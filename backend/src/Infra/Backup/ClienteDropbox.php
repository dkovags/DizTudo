<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/**
 * Envio de arquivos para o Dropbox pela API oficial (sem dependências). Autorização OAuth 2 com refresh token:
 * o app é criado em dropbox.com/developers (acesso "Full Dropbox", permissão files.content.write), o dono autoriza uma
 * vez pelo navegador (rotas /backup/dropbox/autorizar e /retorno) e o refresh token fica num arquivo fora do Git.
 * Arquivos de até 150 MB vão num pedido só (o maior do acervo tem cerca de 26 MB).
 */
final class ClienteDropbox implements DestinoBackup
{
    private const LIMITE = 150 * 1024 * 1024;
    private ?string $acesso = null;

    public function __construct(
        private readonly string $chaveApp,
        private readonly string $segredoApp,
        private readonly string $refreshToken,
    ) {
    }

    public function nome(): string
    {
        return 'dropbox';
    }

    public static function urlAutorizacao(string $chaveApp, string $retorno, string $estado): string
    {
        return 'https://www.dropbox.com/oauth2/authorize?' . http_build_query([
            'client_id' => $chaveApp, 'response_type' => 'code', 'token_access_type' => 'offline',
            'redirect_uri' => $retorno, 'state' => $estado,
        ]);
    }

    /** Troca o código da autorização pelo refresh token (que não expira enquanto o app estiver autorizado). */
    public static function trocarCodigo(string $chaveApp, string $segredoApp, string $codigo, string $retorno): string
    {
        [$status, $resp] = self::post('https://api.dropboxapi.com/oauth2/token', http_build_query([
            'code' => $codigo, 'grant_type' => 'authorization_code', 'redirect_uri' => $retorno,
            'client_id' => $chaveApp, 'client_secret' => $segredoApp,
        ]), ['Content-Type: application/x-www-form-urlencoded']);
        $j = json_decode($resp, true);
        if ($status !== 200 || empty($j['refresh_token'])) throw new ErroBackup("Dropbox recusou a autorização ($status): " . mb_substr($resp, 0, 200), true);
        return (string)$j['refresh_token'];
    }

    public function enviar(string $caminho, string $corpo): void
    {
        if (strlen($corpo) > self::LIMITE) throw new ErroBackup('arquivo maior que 150 MB');
        $arg = self::argumento(['path' => $caminho, 'mode' => 'overwrite', 'autorename' => false, 'mute' => true]);
        for ($tentativa = 1; ; $tentativa++) {
            [$status, $resp, $espera] = self::post('https://content.dropboxapi.com/2/files/upload', $corpo, [
                'Authorization: Bearer ' . $this->acesso(), 'Dropbox-API-Arg: ' . $arg, 'Content-Type: application/octet-stream',
            ]);
            if ($status === 200) return;
            $erro = (string)(json_decode($resp, true)['error_summary'] ?? mb_substr(strip_tags($resp), 0, 200));
            if ($status === 401 && $tentativa === 1) { $this->acesso = null; continue; }        // acesso vencido (dura 4 h)
            if (($status === 429 || $status >= 500) && $tentativa < 4) { sleep(max(1, min(60, $espera ?: 5 * $tentativa))); continue; }
            $parar = $status === 401 || $status === 403 || str_contains($erro, 'insufficient_space');
            throw new ErroBackup("Dropbox ($status): $erro", $parar);
        }
    }

    /**
     * Vários arquivos de uma vez, como a API recomenda para muitos arquivos: cada conteúdo sobe numa sessão própria
     * (em paralelo) e um único finish_batch grava todos, sem disputar a trava de gravação da conta.
     */
    public function enviarVarios(array $arquivos, int $simultaneos = 6): array
    {
        $r = [];
        if (!$arquivos) return $r;
        $token = $this->acesso();
        $entradas = [];
        $ordem = [];
        $autorizacao = false;
        // 1. sessões em paralelo, $simultaneos por vez
        foreach (array_chunk($arquivos, max(1, $simultaneos), true) as $grupo) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($grupo as $caminho => $corpo) {
                if (strlen($corpo) > self::LIMITE) { $r[$caminho] = 'arquivo maior que 150 MB'; continue; }
                $ch = curl_init('https://content.dropboxapi.com/2/files/upload_session/start');
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $corpo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300,
                    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Dropbox-API-Arg: {"close":true}', 'Content-Type: application/octet-stream']]);
                curl_multi_add_handle($mh, $ch);
                $hs[$caminho] = $ch;
            }
            do {
                $st = curl_multi_exec($mh, $ativos);
                if ($ativos) curl_multi_select($mh, 1.0);
            } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $caminho => $ch) {
                $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $resp = (string)curl_multi_getcontent($ch);
                $sessao = json_decode($resp, true)['session_id'] ?? null;
                if ($status === 200 && $sessao) {
                    $entradas[] = ['cursor' => ['session_id' => $sessao, 'offset' => strlen($arquivos[$caminho])],
                        'commit' => ['path' => $caminho, 'mode' => 'overwrite', 'autorename' => false, 'mute' => true]];
                    $ordem[] = $caminho;
                } else {
                    if ($status === 401 || $status === 403) $autorizacao = true;
                    $r[$caminho] = "Dropbox ($status) ao abrir a sessão: " . mb_substr(strip_tags($resp ?: curl_error($ch)), 0, 150);
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        if ($autorizacao && !$entradas) { $this->acesso = null; throw new ErroBackup('Dropbox recusou a autorização', true); }
        if (!$entradas) return $r;
        // 2. um commit para todas
        $corpo = json_encode(['entries' => $entradas], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        for ($tentativa = 1; ; $tentativa++) {
            [$status, $resp, $espera] = self::post('https://api.dropboxapi.com/2/files/upload_session/finish_batch_v2', $corpo, [
                'Authorization: Bearer ' . $token, 'Content-Type: application/json',
            ]);
            if ($status === 200) break;
            if (($status === 429 || $status >= 500) && $tentativa < 4) { sleep(max(1, min(60, $espera ?: 5 * $tentativa))); continue; }
            $erro = (string)(json_decode($resp, true)['error_summary'] ?? mb_substr(strip_tags($resp), 0, 200));
            throw new ErroBackup("Dropbox ($status) no envio em lote: $erro", $status === 401 || $status === 403);
        }
        foreach (json_decode($resp, true)['entries'] ?? [] as $i => $e) {
            $caminho = $ordem[$i] ?? null;
            if ($caminho === null) continue;
            if (($e['.tag'] ?? '') === 'success') { $r[$caminho] = null; continue; }
            $falha = json_encode($e['failure'] ?? $e, JSON_UNESCAPED_SLASHES);
            if (str_contains($falha, 'insufficient_space')) throw new ErroBackup('Dropbox sem espaço', true);
            $r[$caminho] = 'Dropbox recusou: ' . mb_substr($falha, 0, 200);
        }
        foreach ($ordem as $c) if (!array_key_exists($c, $r)) $r[$c] = 'Dropbox não confirmou o envio';
        return $r;
    }

    public function mover(string $de, string $para): bool
    {
        $corpo = json_encode(['from_path' => $de, 'to_path' => $para, 'autorename' => false], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        for ($tentativa = 1; ; $tentativa++) {
            [$status, $resp, $espera] = self::post('https://api.dropboxapi.com/2/files/move_v2', $corpo, [
                'Authorization: Bearer ' . $this->acesso(), 'Content-Type: application/json',
            ]);
            if ($status === 200) return true;
            $erro = (string)(json_decode($resp, true)['error_summary'] ?? mb_substr(strip_tags($resp), 0, 200));
            if ($status === 409 && str_contains($erro, 'from_lookup/not_found')) return false;   // sumiu: enviar de novo
            if ($status === 409 && str_contains($erro, 'to/conflict')) return true;              // já está no destino
            if ($status === 401 && $tentativa === 1) { $this->acesso = null; continue; }
            if (($status === 429 || $status >= 500) && $tentativa < 4) { sleep(max(1, min(60, $espera ?: 5 * $tentativa))); continue; }
            throw new ErroBackup("Dropbox ($status): $erro", $status === 401 || $status === 403);
        }
    }

    /** Cabeçalho Dropbox-API-Arg: JSON só com ASCII (acentos como \uXXXX, como a API exige). */
    public static function argumento(array $dados): string
    {
        return json_encode($dados, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function acesso(): string
    {
        if ($this->acesso !== null) return $this->acesso;
        [$status, $resp] = self::post('https://api.dropboxapi.com/oauth2/token', http_build_query([
            'grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken,
            'client_id' => $this->chaveApp, 'client_secret' => $this->segredoApp,
        ]), ['Content-Type: application/x-www-form-urlencoded']);
        $j = json_decode($resp, true);
        if ($status !== 200 || empty($j['access_token'])) throw new ErroBackup("Dropbox não renovou o acesso ($status): " . mb_substr($resp, 0, 200), true);
        return $this->acesso = (string)$j['access_token'];
    }

    /** @return array{0:int,1:string,2:int} status, corpo e segundos de espera pedidos (Retry-After) */
    private static function post(string $url, string $corpo, array $cabecalhos): array
    {
        $espera = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $corpo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $cabecalhos,
            CURLOPT_HEADERFUNCTION => function ($ch, string $linha) use (&$espera) {
                if (stripos($linha, 'retry-after:') === 0) $espera = (int)trim(substr($linha, 12));
                return strlen($linha);
            },
        ]);
        $resp = (string)curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        if ($status === 0) throw new ErroBackup('sem resposta do Dropbox: ' . $erro);
        return [$status, $resp, $espera];
    }
}
