<?php
declare(strict_types=1);

namespace DizTudo\Infra;

use DizTudo\Infra\Db\Database;

/**
 * Publica no banco central (diztudo.servidor_logs, migração 047) o fim dos logs do acervo, as travas, as marcas e os
 * processos do DizTudo, para que possam ser lidos sem acesso ao servidor. Cadeias de conexão, chaves, tokens e senhas
 * são mascarados antes de gravar. Falhas aqui nunca param o cron.
 */
final class ServidorLogs
{
    private const LINHAS = 200;
    private const BYTES = 40_000;

    public static function publicar(Database $db, string $dir): void
    {
        try {
            if (!$db->one("select to_regclass('diztudo.servidor_logs')::text as t")['t']) return;
            $linhas = [];
            foreach (glob(rtrim($dir, '/') . '/acervo_*.log') ?: [] as $arq) {
                $linhas[] = [basename($arq), self::mascarar(self::fim($arq)), (int)@filesize($arq), date('c', (int)@filemtime($arq))];
            }
            $marcas = [];
            foreach (array_merge(glob(rtrim($dir, '/') . '/acervo_*.txt') ?: [], glob(sys_get_temp_dir() . '/diztudo_acervo*.lock') ?: []) as $arq) {
                $tam = (int)@filesize($arq);
                $conteudo = $tam > 0 && $tam <= 300 ? trim((string)@file_get_contents($arq)) : "($tam bytes)";
                $livre = null;
                if (str_ends_with($arq, '.lock') && ($h = @fopen($arq, 'r'))) {
                    $livre = @flock($h, LOCK_EX | LOCK_NB);
                    if ($livre) @flock($h, LOCK_UN);
                    @fclose($h);
                }
                $marcas[] = date('Y-m-d H:i:s', (int)@filemtime($arq)) . '  ' . basename($arq) . '  ' . self::mascarar($conteudo)
                    . ($livre === null ? '' : ($livre ? '  [livre]' : '  [em uso]'));
            }
            $linhas[] = ['_marcas_e_travas', implode("\n", $marcas), null, null];
            if (function_exists('exec')) {
                $ps = [];
                @exec('ps -eo pid=,etimes=,args= 2>/dev/null', $ps);
                $ps = array_values(array_filter($ps, fn($l) => str_contains($l, 'acervo.php') || str_contains($l, 'diztudo')));
                $linhas[] = ['_processos', $ps ? self::mascarar(implode("\n", $ps)) : '(ps indisponível ou nenhum processo)', null, null];
            }
            foreach ($linhas as [$nome, $conteudo, $bytes, $mod]) {
                $db->execute('insert into diztudo.servidor_logs (nome, conteudo, bytes, modificado_em, atualizado_em) values (?, ?, ?, ?, now())
                    on conflict (nome) do update set conteudo = excluded.conteudo, bytes = excluded.bytes, modificado_em = excluded.modificado_em, atualizado_em = now()',
                    [$nome, $conteudo, $bytes, $mod]);
            }
        } catch (\Throwable) {
            // o log no banco é só para consulta; nunca atrapalha o trabalho
        }
    }

    /** Últimas linhas do arquivo (no máximo LINHAS e BYTES). */
    public static function fim(string $arq): string
    {
        $tam = (int)@filesize($arq);
        $h = @fopen($arq, 'r');
        if (!$h) return '';
        if ($tam > self::BYTES) fseek($h, -self::BYTES, SEEK_END);
        $txt = (string)stream_get_contents($h);
        fclose($h);
        $l = explode("\n", rtrim($txt, "\n"));
        if ($tam > self::BYTES) array_shift($l);   // primeira linha cortada no meio
        return mb_scrub(implode("\n", array_slice($l, -self::LINHAS)), 'UTF-8');
    }

    /** Mascara cadeias de conexão, chaves de API, tokens, senhas e URLs assinadas. */
    public static function mascarar(string $t): string
    {
        $t = (string)preg_replace('#\b(postgres(?:ql)?|mysql)://\S+#i', '$1://[oculto]', $t);
        $t = (string)preg_replace('/\b(senha|password|passwd|secret|segredo|token|api[_-]?key|chave|authorization|bearer)(["\']?\s*[:=]\s*|\s+)["\']?[^\s"\',;]+/i', '$1$2[oculto]', $t);
        $t = (string)preg_replace('/(X-Amz-(?:Signature|Credential|Security-Token)=)[^&\s]+/i', '$1[oculto]', $t);
        $t = (string)preg_replace('/\b(sk-[A-Za-z0-9_\-]{10,}|nak_live_[A-Za-z0-9]+|AIza[0-9A-Za-z_\-]{20,}|ya29\.[0-9A-Za-z_\-]+|eyJ[A-Za-z0-9_\-]{20,}\.[A-Za-z0-9_\-.]+)/', '[oculto]', $t);
        return $t;
    }
}
