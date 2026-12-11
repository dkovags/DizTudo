#!/usr/bin/env bash
# PD0031: preparar RPMs em container OL9 x86_64 descartável, NUNCA na micro-2.
# Entrada: exportação rpmdb --exportdb do destino recuperado, em /input/rpm.headers.
# Saída: diretório /output/rpms e manifestos locais. Não recebe credenciais.
set -Eeuo pipefail
export LC_ALL=C
umask 077
[[ $(id -u) == 0 && $(uname -m) == x86_64 ]]
. /etc/os-release
[[ $ID == ol && $VERSION_ID == 9.8 ]]
[[ -s /input/rpm.headers && -d /output && -z $(ls -A /output) ]]
root=$(mktemp -d /tmp/pg17-rpmroot.XXXXXX)
repos=$(mktemp -d /tmp/pg17-repos.XXXXXX)
trap 'rm -rf -- "$root" "$repos"' EXIT
rpm --root "$root" --initdb
rpmdb --root "$root" --importdb </input/rpm.headers
rpm --root "$root" -q oraclelinux-release >/dev/null
rpm --root "$root" -qa --qf '%{NAME}\t%{ARCH}\t%{EPOCHNUM}:%{VERSION}-%{RELEASE}\n' | sort > /output/installed.tsv
[[ -s /output/installed.tsv ]]
mkdir -p "$root/etc/dnf/modules.d" /output/rpms
printf '[postgresql]\nname=postgresql\nstream=\nprofiles=\nstate=disabled\n' > "$root/etc/dnf/modules.d/postgresql.module"
# URLs fixas de fontes oficiais; OL9.8 para BaseOS e PGDG.
cat > "$repos/official.repo" <<'REPOS'
[ol98-base]
name=Oracle Linux 9.8 BaseOS
baseurl=https://yum.oracle.com/repo/OracleLinux/OL9/8/baseos/base/x86_64/
enabled=1
gpgcheck=1
sslverify=1
skip_if_unavailable=0
[ol9-appstream]
name=Oracle Linux 9 AppStream
baseurl=https://yum.oracle.com/repo/OracleLinux/OL9/appstream/x86_64/
enabled=1
gpgcheck=1
sslverify=1
skip_if_unavailable=0
[pgdg-common]
name=PGDG common
baseurl=https://download.postgresql.org/pub/repos/yum/common/redhat/rhel-9.8-x86_64/
enabled=1
gpgcheck=1
sslverify=1
skip_if_unavailable=0
[pgdg17]
name=PGDG PostgreSQL 17
baseurl=https://download.postgresql.org/pub/repos/yum/17/redhat/rhel-9.8-x86_64/
enabled=1
gpgcheck=1
sslverify=1
skip_if_unavailable=0
REPOS
# Resolver usando os cabeçalhos do destino em uma raiz isolada. Sem aplicar transação.
# Chaves ausentes não são importadas automaticamente: falhar e investigar.
dnf --installroot="$root" --releasever=9 --setopt=module_platform_id=platform:el9 \
    --setopt=reposdir="$repos" --setopt=install_weak_deps=False \
    --setopt=localpkg_gpgcheck=True --setopt=keepcache=True \
    --setopt=max_parallel_downloads=2 --downloadonly --downloaddir=/output/rpms \
    -y install postgresql17-server postgresql17-contrib
shopt -s nullglob
rpms=(/output/rpms/*.rpm)
(("${#rpms[@]}" > 0))
: > /output/packages.tsv
for f in "${rpms[@]}"; do
    # Exigir assinatura válida com chave já confiada pelo destino, não só digest.
    verify=$(rpmkeys --root "$root" --checksig --verbose "$f")
    grep -Eq 'Signature.*: OK$' <<<"$verify"
    if grep -Eqi 'NOKEY|NOT OK|NOTTRUSTED|BAD' <<<"$verify"; then exit 1; fi
    name=$(rpm -qp --qf '%{NAME}' "$f")
    arch=$(rpm -qp --qf '%{ARCH}' "$f")
    [[ "$arch" == x86_64 || "$arch" == noarch ]]
    # Não aceitar atualização de pacotes já instalados nesta fase.
    if awk -F '\t' -v n="$name" '$1==n{found=1} END{exit !found}' /output/installed.tsv; then
        printf 'BLOCKED_EXISTING_PACKAGE=%s\n' "$name" >&2
        exit 1
    fi
    rpm -qp --qf '%{NAME}\t%{ARCH}\t%{EPOCHNUM}:%{VERSION}-%{RELEASE}\n' "$f" >> /output/packages.tsv
done
grep -q '^postgresql17-server[[:space:]]' /output/packages.tsv
grep -q '^postgresql17-contrib[[:space:]]' /output/packages.tsv
# Testar dependências no clone; o destino ainda fará seu próprio teste.
rpm --root "$root" -U --test "${rpms[@]}"
(cd /output/rpms && sha256sum -- *.rpm) > /output/SHA256SUMS
sort -o /output/packages.tsv /output/packages.tsv
printf 'BUNDLE_PREPARED=1\nRPM_COUNT=%s\n' "${#rpms[@]}"
