"use strict";

const $ = selector => document.querySelector(selector);
const form = $("form");
const inputs = [...form.querySelectorAll("input,textarea")];
const demo = document.documentElement.dataset.mode === "demo";
const examples = [
  ["Lia Alves", "lia@example.test", "Olá! Quero saber mais sobre a integração do formulário com a API."],
  ["Mateus Luz", "mateus@example.test", "Vocês têm disponibilidade para uma conversa na próxima semana?"],
  ["Elisa Reis", "elisa@example.test", "Podem enviar um orçamento para uma loja com catálogo digital?"],
];
const messages = {
  201: ["Created", "Contato criado. Repita a requisição para receber o mesmo protocolo."],
  200: ["OK", "Mesmo protocolo. Nenhuma mensagem duplicada."],
  409: ["Conflict", "Esta chave já foi usada com outros dados. Use “Enviar nova mensagem” para criar outro contato."],
  422: ["Unprocessable Content", "Revise os campos indicados e tente novamente."],
  429: ["Too Many Requests", "Limite de cinco novos contatos por minuto."],
  503: ["Service Unavailable", "Não foi possível confirmar a gravação. Mantenha os dados e tente novamente com a mesma chave."],
};
let current = 0;
let key = crypto.randomUUID();
let format = "json";
let accepted = false;
let busy = false;
const receipts = new Map();
let quota = { minute: -1, count: 0 };

if (!demo) {
  $("#mode").textContent = "API local · PHP + MySQL";
  $("#context").textContent = "Os dados são salvos no MySQL local. Use dados fictícios. O envio de e-mail é simulado.";
}

function simulate(data) {
  const clean = Object.fromEntries(Object.entries(data).map(([field, value]) => [field, value.trim()]));
  const fields = {};
  for (const [field,min,max] of [["name",2,80],["email",3,254],["message",10,2000]]) {
    const value = clean[field];
    const length = [...value].length;
    if (length < min || length > max) fields[field] = "invalid_length";
    else if (/[\x00-\x09\x0b-\x1f\x7f]/.test(value)) fields[field] = "invalid_characters";
    else if (field === "email" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) fields[field] = "invalid_email";
  }
  if (Object.keys(fields).length) return [422, {error:"validation_failed", fields}];
  const saved = receipts.get(key);
  const payload = JSON.stringify(clean);
  if (saved && saved.payload !== payload) return [409, {error:"key_conflict"}];
  const minute = Math.floor(Date.now()/60000);
  if (minute !== quota.minute) quota = {minute, count:0};
  if (!saved && quota.count >= 5) return [429, {error:"rate_limited", retry_after:60 - Math.floor(Date.now()/1000)%60}];
  if (!saved) {
    receipts.set(key, {payload, id:crypto.randomUUID().replaceAll("-","")});
    quota.count++;
  }
  return [saved ? 200 : 201, {id:receipts.get(key).id, replayed:Boolean(saved), delivery:"simulated"}];
}

async function submit(data) {
  if (demo) return simulate(data);
  const response = await fetch("/api/contacts", {
    method:"POST",
    headers:{"Content-Type":"application/json","Idempotency-Key":key},
    body:JSON.stringify(data),
    signal:AbortSignal.timeout(8000),
  });
  return [response.status, await response.json()];
}

function paint(node, data) {
  const json = JSON.stringify(data, null, 2);
  node.replaceChildren();
  const tokens = /"(?:\\.|[^"\\])*"|true|false|\d+/g;
  let index = 0;
  for (const match of json.matchAll(tokens)) {
    const piece = document.createElement("span");
    piece.className = json[match.index+match[0].length] === ":" ? "prop" : match[0][0] === '"' ? "value" : "bool";
    piece.textContent = match[0];
    node.append(json.slice(index,match.index), piece);
    index = match.index+match[0].length;
  }
  node.append(json.slice(index));
}

const read = () => Object.fromEntries(new FormData(form));
function showRequest() {
  $("#counter").textContent = [...$("#message-text").value].length + " / 2000";
  $("#key").textContent = key;
  $("#json").setAttribute("aria-pressed", format === "json");
  $("#curl").setAttribute("aria-pressed", format === "curl");
  const data = read();
  if (format === "json") paint($("#payload"), data);
  else {
    const body = JSON.stringify(data).replaceAll("'", "'\\''");
    $("#payload").textContent = "curl http://127.0.0.1:8080/api/contacts \\\n  -H 'Content-Type: application/json' \\\n  -H 'Idempotency-Key: " + key + "' \\\n  --data '" + body + "'";
  }
}

function showErrors(errors = {}) {
  const hints = {name:"Informe um nome com 2 a 80 caracteres.",email:"Informe um e-mail válido.",message:"Escreva de 10 a 2.000 caracteres."};
  for (const input of inputs) {
    const code = errors[input.name];
    input.setAttribute("aria-invalid", Boolean(code));
    $("#" + input.name + "-error").textContent = !code ? "" :
      code === "invalid_characters" ? "Remova os caracteres de controle." : hints[input.name];
  }
}

async function send(retry) {
  if (busy) return;
  if (!retry && accepted) {
    key = crypto.randomUUID();
    accepted = false;
  }
  busy = true;
  showRequest();
  const data = read();
  inputs.forEach(input => input.readOnly = true);
  $("#sample").disabled = $(".primary").disabled = $(".repeat").disabled = true;
  $("#status").textContent = "Enviando…";
  $("#body").hidden = true;
  $("#feedback").textContent = "";
  let status, result;
  try {
    [status, result] = await submit(data);
  } catch {
    status = 0;
    result = {error:"network_error"};
  } finally {
    busy = false;
    inputs.forEach(input => input.readOnly = false);
    $("#sample").disabled = $(".primary").disabled = false;
  }
  accepted = accepted || status === 201 || status === 200 || status === 409;
  $(".repeat").disabled = !accepted && status !== 503 && status !== 0;
  const [title, detail] = messages[status] || ["", messages[503][1]];
  $("#status").textContent = status ? (status + " " + title).trim() : "Falha de conexão";
  $("#status").dataset.kind = status >= 200 && status < 300 ? "ok" : "error";
  $("#body").hidden = false;
  paint($("#body"), result);
  $("#feedback").textContent = detail + (status === 429 ? " Tente em " + result.retry_after + " s." : "");
  showErrors(result.fields);
  $("#send").textContent = accepted ? "Enviar nova mensagem" : "Enviar mensagem";
  if (status === 422) form.querySelector('[aria-invalid="true"]')?.focus();
  else if (matchMedia("(max-width: 850px)").matches) $(".response").scrollIntoView({block:"center"});
}

form.addEventListener("submit", e => { e.preventDefault(); send(false); });
form.addEventListener("input", () => {
  showRequest();
  showErrors();
  if (!$("#body").hidden) $("#feedback").textContent = "Resposta anterior. Os campos mudaram desde a última requisição.";
});
$(".repeat").onclick = () => send(true);
$("#sample").onclick = () => {
  current = (current+1) % examples.length;
  inputs.forEach((input,i) => input.value = examples[current][i]);
  key = crypto.randomUUID();
  accepted = false;
  $(".repeat").disabled = true;
  $("#send").textContent = "Enviar mensagem";
  $("#body").hidden = true;
  $("#status").textContent = "Aguardando envio";
  delete $("#status").dataset.kind;
  $("#feedback").textContent = "Exemplo carregado com uma nova chave.";
  showErrors();
  showRequest();
};
for (const tab of ["json","curl"]) {
  $("#" + tab).onclick = () => { format = tab; showRequest(); };
}
$("#copy").onclick = async () => {
  try {
    await navigator.clipboard.writeText($("#payload").textContent);
    $("#copy span").textContent = "Copiado";
  } catch {
    const range = document.createRange();
    range.selectNodeContents($("#payload"));
    getSelection().removeAllRanges();
    getSelection().addRange(range);
    $("#copy span").textContent = "Use Ctrl+C";
  }
  setTimeout(() => $("#copy span").textContent = "Copiar", 1800);
};
$("#guide").onclick = () => $("dialog").showModal();
$("#close").onclick = () => $("dialog").close();
showRequest();
