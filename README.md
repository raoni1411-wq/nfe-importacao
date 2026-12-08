# NF-e de importação (DI e DUIMP)

Sistema web que lê a DI (XML ou PDF) ou a DUIMP (PDF), calcula a NF-e de entrada de importação e transmite direto à SEFAZ com o certificado A1 de cada empresa, sem serviço intermediário pago por nota.

## Como funciona
- `public/app.html`: a tela (leitura da DI/DUIMP, cálculo, espelho DANFE, XML).
- `public/index.php`: API com login, empresas, certificado, transportadoras e notas.
- `src/Emissor.php`: assina, valida no schema oficial (PL_010, com IBS/CBS) e transmite usando a biblioteca livre [sped-nfe](https://github.com/nfephp-org/sped-nfe); DANFE com [sped-da](https://github.com/nfephp-org/sped-da).
- `src/Crypto.php`: certificado e senha guardados criptografados (libsodium) com `APP_KEY`.

## Rodar localmente
```
composer install
export APP_KEY=$(php -r "echo base64_encode(random_bytes(32));")
php -S 127.0.0.1:8080 public/index.php
```

## Publicar (Docker)
Use o `Dockerfile`. Defina `APP_KEY` e monte um volume persistente em `/var/www/html/data` (ou use PostgreSQL via `DB_DSN`). Sirva sempre por HTTPS.

## Primeiros passos
1. Crie a conta, cadastre a empresa e deixe o ambiente em **Homologação**.
2. Envie o certificado A1 (.pfx) com a senha.
3. Leia uma DI, confira e clique em **Salvar e transmitir à SEFAZ**. Em homologação a nota não tem valor fiscal.
4. Quando as notas de teste forem autorizadas, mude a empresa para **Produção**.

## Ainda não feito
Cancelamento, carta de correção, inutilização, contingência e envio do XML por e-mail.
