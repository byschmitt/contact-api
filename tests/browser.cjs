const {chromium} = require("playwright");
const assert = require("node:assert/strict");
const path = require("node:path");
const {pathToFileURL} = require("node:url");

async function test() {
  const local = process.env.CONTACT_URL;
  const demo = !local;
  if (local && !/^http:\/\/127\.0\.0\.1:\d+\/$/.test(local)) throw Error("Use a local test server");
  const browser = await chromium.launch();
  try {
    for (const width of [1440,390,320]) {
      const page = await browser.newPage({viewport:{width,height:width===1440?1000:844}});
      if (demo) await page.clock.setFixedTime(new Date("2026-01-01T10:00:15Z"));
      const errors = [];
      page.setDefaultTimeout(6000);
      page.on("pageerror", e => errors.push(e.message));
      page.on("request", r => {
        if (demo ? !r.url().startsWith("file:") : !r.url().startsWith(local)) errors.push(r.url());
      });
      const $ = sel => page.locator(sel);
      const status = code => page.waitForFunction(n => document.querySelector("#status").innerText.startsWith(n), String(code));
      const capture = async name => {
        if (demo && process.argv.includes("--screenshots")) {
          await page.evaluate(() => document.fonts.ready);
          await page.screenshot({path:"docs/"+name+".png",fullPage:true,animations:"disabled"});
        }
      };
      await page.goto(local || pathToFileURL(path.resolve("public/index.html")).href);
      assert.equal(await $("html").getAttribute("data-mode"),demo?"demo":"api");
      await $("#guide").click();
      await $("dialog[open]").waitFor();
      await page.keyboard.press("Escape");
      await $("#curl").click();
      assert.match(await $("#payload").textContent(),/Idempotency-Key:/);
      await $("#json").click();
      await $(".primary").click();
      await status(201);
      const first = JSON.parse(await $("#body").textContent());
      assert.equal(first.replayed,false);
      assert.equal(first.delivery,"simulated");
      if(width===1440) await capture("playground");
      await $(".repeat").click();
      await status(200);
      const replay = JSON.parse(await $("#body").textContent());
      assert.equal(replay.id,first.id);
      assert.equal(replay.replayed,true);
      if(width===390) await capture("reenvio");
      await $("#name").fill("Outra Pessoa");
      await $(".repeat").click();
      await status(409);
      await $("#email").fill("invalido");
      await $(".primary").click();
      await status(422);
      assert.equal(await $("#email").getAttribute("aria-invalid"),"true");
      await $("#sample").click();
      assert.equal(await $(".repeat").isDisabled(),true);
      await $("#message-text").fill("Teste com 'aspas' e <strong>texto</strong>.");
      assert.equal(await $("#payload strong").count(),0);
      await $("#curl").click();
      assert.ok((await $("#payload").textContent()).includes("'\\''aspas'\\''"));
      await $("#json").click();
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
      if (demo) {
        for(let i=0;i<5;i++) await $(".primary").click();
        await status(429);
      }
      assert.deepEqual(errors,[]);
      console.log(width,demo?"static":"HTTP", "OK");
      await page.close();
    }
  } finally { await browser.close(); }
}
test().catch(error=>{console.error(error);process.exitCode=1;});
