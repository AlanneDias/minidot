# Infraestrutura (referência)

Arquivos que vivem fora do repositório, no servidor `20.20.20.155`.
Versionados aqui para que a configuração não exista só na máquina.

| Arquivo | Destino no servidor |
|---|---|
| `nginx-geoip2.conf` | `/etc/nginx/conf.d/geoip2.conf` |
| `minidot-geoip-update.sh` | `/usr/local/bin/minidot-geoip-update` (755) |

Cron da atualização mensal, em `/etc/cron.d/minidot-geoip`:

```
17 4 5 * * root /usr/local/bin/minidot-geoip-update >> /var/log/minidot-geoip.log 2>&1
```

Instalação do módulo e da base:

```bash
apt-get install -y libnginx-mod-http-geoip2 mmdb-bin
mkdir -p /var/lib/geoip
/usr/local/bin/minidot-geoip-update
```

As variáveis `GEO_COUNTRY`, `GEO_REGION` e `GEO_CITY` são passadas ao PHP
pelo bloco `location ^~ /api/` do vhost `minidot`.

| `minidot-deploy.sh` | `/usr/local/bin/minidot-deploy` (755) |

## Deploy

```bash
sudo minidot-deploy             # reimplanta a ref publicada
sudo minidot-deploy main        # troca de ref
```

Descarta alterações locais não versionadas (anunciando no log), valida
`nginx -t` antes de recarregar, restaura `640` em `api/config.php` — que o
`chmod 644` da varredura de permissões deixaria legível por qualquer
usuário do sistema — e faz smoke test HTTP no final, saindo com erro se o
site não responder.
