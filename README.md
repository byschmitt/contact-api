# Contact API

**[Experimentar a demo](https://byschmitt.github.io/contact-api/)** · [Ver testes no GitHub Actions](https://github.com/byschmitt/contact-api/actions/workflows/test.yml)

O visitante envia uma mensagem, a conexão cai e o navegador tenta de novo. O servidor já gravou o primeiro pedido. Como evitar dois contatos na caixa de entrada?

O Contact API identifica cada envio por uma chave. Ao receber os mesmos dados com a mesma chave, devolve o protocolo original. O exemplo funciona até quando duas requisições chegam ao mesmo tempo.

Projeto pessoal de [Alan Schmitt](https://github.com/byschmitt) · [Contrato OpenAPI](docs/openapi.yaml) · [Reenvio no celular](docs/reenvio.png)

> **English** · Contact API is a PHP and MySQL contact form backend. It uses idempotency keys and transactions to prevent duplicate submissions, even during concurrent retries. The interactive demo shows requests and responses. Run the PHP server for real database writes or open the static simulator offline. Email delivery is simulated in both modes.

![Formulário e inspetor HTTP mostrando o JSON enviado e o protocolo devolvido com status 201](docs/playground.png)

## Experimentar em um minuto

Abra a [demo online](https://byschmitt.github.io/contact-api/) ou baixe o ZIP, extraia a pasta e abra `public/index.html` em um navegador recente. A simulação funciona sem instalação. Os dados ficam na memória da aba e são descartados ao recarregar.

1. Clique em **Enviar mensagem**. Observe o status `201` e o campo `id`.
2. Clique em **Repetir requisição**. O status muda para `200`, o campo `replayed` passa a `true` e o protocolo permanece igual.
3. Altere a mensagem e repita a requisição. O servidor recusa a troca de conteúdo sob a mesma chave com `409`.
4. Clique em **Enviar nova mensagem** para gerar outra chave. Experimente também um e-mail inválido e veja a resposta `422`.

O inspetor exibe o JSON e um comando cURL para Bash. Os dados de exemplo são fictícios. A simulação reproduz os cenários principais, com validação simplificada de e-mail e cota por aba. As garantias de concorrência e persistência dependem da API com MySQL.

## Executar com MySQL

Com Docker e o plugin Docker Compose v2 instalados, execute na raiz do projeto.

```sh
docker compose up --build -d --wait app
```

Abra [a interface local](http://127.0.0.1:8080/) e confira o indicador **API local · PHP + MySQL**. O [endpoint de saúde](http://127.0.0.1:8080/api/health) verifica o acesso à tabela de contatos. A porta HTTP fica restrita ao computador local. O banco roda na rede interna do Compose.

O MySQL cria as tabelas na primeira inicialização do volume. O arquivo [`.env.example`](.env.example) mostra os valores de desenvolvimento que podem ser substituídos em `.env` antes da primeira execução. Use somente dados fictícios. Para parar os serviços e preservar os registros locais, execute `docker compose down`.

### Enviar pelo terminal

```sh
curl -i http://127.0.0.1:8080/api/contacts \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: 01829f26-94ef-47d7-87fa-3515e69545c9' \
  --data '{"name":"Lia Alves","email":"lia@example.test","message":"Quero integrar o formulário ao meu site."}'
```

Exemplo da primeira resposta, com HTTP `201 Created`.

```json
{
  "id": "0b8212b5729a413f92884189dbd367f7",
  "replayed": false,
  "delivery": "simulated"
}
```

Repita o comando e consulte o banco para conferir quantos registros foram criados com essa chave.

```sh
docker compose exec db mysql -ucontact -p contact
```

Informe a senha local de `DB_PASSWORD`. No console do MySQL, execute a consulta abaixo.

```sql
SELECT c.id, COUNT(m.contact_id) AS entregas_simuladas
FROM contacts AS c
LEFT JOIN mail_previews AS m ON m.contact_id = c.id
WHERE c.request_key = '01829f26-94ef-47d7-87fa-3515e69545c9'
GROUP BY c.id;
```

O resultado esperado é uma linha com o protocolo e uma entrega simulada.

## Contrato HTTP

`POST /api/contacts` aceita um objeto JSON de até 16 KiB e exige um UUID v4 no cabeçalho `Idempotency-Key`. A chave identifica o envio lógico e deve ser preservada em tentativas após falha de rede. Uma nova chave cria outro contato, mesmo com texto idêntico.

| Campo | Validação |
| --- | --- |
| `name` | 2 a 80 caracteres, em uma linha |
| `email` | E-mail válido de até 254 caracteres |
| `message` | 10 a 2.000 caracteres, com quebras de linha permitidas |
| `website` | Campo antispam opcional. Se enviado, deve ser uma string vazia |

| HTTP | Resultado |
| --- | --- |
| 201 / 200 | Novo contato / repetição com o protocolo original |
| 400 / 405 | JSON, objeto ou chave inválida / método não permitido |
| 409 | Chave existente com conteúdo diferente |
| 413 / 415 | Corpo grande demais / tipo de conteúdo incorreto |
| 422 | Erros de validação por campo |
| 429 | Cota atingida. O cabeçalho `Retry-After` informa a espera em segundos |
| 503 | Serviço indisponível. Tente novamente com a mesma chave |

## Decisões de implementação

- **PHP 8.4 e PDO** · O [roteador](router.php) separa a interface dos endpoints. A [validação](src/http.php) remove espaços nas bordas, normaliza quebras de linha, rejeita campos extras e conta caracteres Unicode. A API não oferece uma rota pública para listar mensagens.
- **MySQL 8.4 e InnoDB** · A [migração](database/001_contacts.sql) impõe unicidade à chave. A [transação](src/storage.php) usa consultas parametrizadas e compara os dados normalizados sob bloqueio. Uma falha ao registrar a entrega desfaz também o contato e o consumo de cota.
- **Controle de frequência** · Cada endereço de conexão pode criar cinco contatos por minuto de relógio. O banco guarda um identificador derivado do IP com HMAC. Repetições com sucesso não consomem a cota. Atrás de um proxy, usuários podem compartilhar o mesmo limite.
- **HTML, CSS e JavaScript** · A mesma [interface](public/) funciona como simulador estático ou cliente da API. Nenhum modo envia e-mails externos. A tabela `mail_previews` registra apenas a referência ao contato e a data.

## Testes

A suíte de integração usa duas instâncias HTTP para disputar a mesma chave e uma terceira para simular indisponibilidade. Ela limpa as tabelas de uma base de testes dedicada, `contact_test`. O Compose mantém esse banco em memória, separado do volume da aplicação.

```sh
docker compose --profile test run --build --rm tests
docker compose --profile test stop check-db
```

Para testar o navegador, instale Node.js 24 e execute os comandos a seguir.

```sh
npm ci
npx playwright install chromium
npm test
npm run screenshots
```

Com o servidor ativo e a cota local livre, execute `CONTACT_URL=http://127.0.0.1:8080/ npm test` no Bash para testar contra o banco. No PowerShell, defina `$env:CONTACT_URL='http://127.0.0.1:8080/'` antes de `npm test`. Esse modo cria três contatos fictícios.

[Integração PHP](tests/integration.php) · [Testes Playwright](tests/browser.cjs) · [GitHub Actions](.github/workflows/test.yml)

## Limites e melhorias futuras

O servidor embutido do PHP e as credenciais de exemplo são para desenvolvimento local. O fluxo manual de [GitHub Pages](.github/workflows/pages.yml) distribui somente a pasta `public/` com a simulação.

Para uso real, definir uma política de retenção e limpeza das mensagens e das cotas expiradas, selecionar a infraestrutura HTTP e integrar uma fila de entrega com tentativas controladas e monitoramento. O projeto atual não encaminha mensagens para terceiros.

## Licença

Código sob [Apache 2.0](LICENSE). Consulte os [avisos de autoria](NOTICE). As fontes [DM Sans](public/assets/LICENSE-dm-sans.txt) e [IBM Plex Mono](public/assets/ibm-plex-mono-LICENSE.txt) usam a SIL Open Font License 1.1.
