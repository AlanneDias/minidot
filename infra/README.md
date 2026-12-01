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

## Deploy automático (GitHub Actions)

O workflow `.github/workflows/deploy.yml` roda `sudo minidot-deploy <branch>`
no servidor por SSH a cada push na branch publicada (variável do repositório
`DEPLOY_BRANCH`, padrão `feat/painel-mysql`). Ao fazer merge na `main`, mude
`DEPLOY_BRANCH` para `main`.

### No servidor (uma vez)

```bash
sudo adduser --disabled-password --gecos "" deploy
# chave dedicada ao deploy: gere em outra máquina (ssh-keygen -t ed25519 -f minidot-deploy)
sudo install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
echo 'restrict ssh-ed25519 AAAA...chave-publica... github-deploy' | \
  sudo tee /home/deploy/.ssh/authorized_keys
sudo chown deploy:deploy /home/deploy/.ssh/authorized_keys
sudo chmod 600 /home/deploy/.ssh/authorized_keys
# o usuário só pode rodar o script de deploy, nada mais
echo 'deploy ALL=(root) NOPASSWD: /usr/local/bin/minidot-deploy' | \
  sudo tee /etc/sudoers.d/minidot-deploy
sudo chmod 440 /etc/sudoers.d/minidot-deploy && sudo visudo -c
```

A porta SSH do servidor precisa estar acessível pela internet (ou liberada
para os IPs do GitHub Actions).

### No GitHub (Settings > Secrets and variables > Actions > Secrets)

| Secret | Valor |
|---|---|
| `DEPLOY_HOST` | `20.20.20.155` |
| `DEPLOY_USER` | `deploy` |
| `DEPLOY_PORT` | opcional, se não for 22 |
| `DEPLOY_SSH_KEY` | chave **privada** gerada acima |
| `DEPLOY_KNOWN_HOSTS` | saída de `ssh-keyscan -p 22 20.20.20.155` |

Para rodar manualmente: Actions > "Deploy minidot.me" > Run workflow.
