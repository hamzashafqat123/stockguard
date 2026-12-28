const $ = (id) => document.getElementById(id);
const BUYERS = 60;
const STOCK = 12;

const about = {
  guarded: "One UPDATE checks the free stock and takes it. While one buyer has the row, PostgreSQL makes the others wait, and then checks the new numbers. The ledger row is written by the same statement. Unpaid lamps go back on the shelf after 25 seconds.",
  unsafe: "Each buyer reads the counter, decides, and writes the new number a few milliseconds later. Others read the same number in between, so they take the same lamp, and the counter forgets all but one of them. Being inside a transaction does not help.",
};

let code = null; // the SKU of the last guarded sale
let timer = null;

const mode = () => document.querySelector("input[name=mode]:checked").value;

async function call(path, options) {
  const response = await fetch(path, options);
  const body = await response.json();
  if (!response.ok) throw new Error(body.detail ?? body.title);
  return body;
}

function clear() {
  clearTimeout(timer);
  code = null;
  $("buyers").replaceChildren(...Array.from({ length: BUYERS }, () => document.createElement("i")));
  for (const id of ["promised", "counter", "real", "difference"]) $(id).textContent = "-";
  $("verdict").textContent = `${STOCK} lamps are on the shelf`;
  $("sale").classList.remove("wrong");
  $("difference").classList.remove("wrong");
  $("holds").hidden = true;
  $("source").textContent = mode() === "guarded" ? "Rebuilt from the ledger" : "Buyers with a promise";
  $("about").textContent = about[mode()];
}

// Shows the answers again, in the order in which they were given.
async function replay(buyers) {
  let promised = 0;
  for (const [i, buyer] of buyers.entries()) {
    if (buyer.got) promised += 1;
    $("buyers").children[i].className = !buyer.got ? "no" : promised > STOCK ? "over" : "yes";
    $("promised").textContent = promised;
    $("sale").classList.toggle("wrong", promised > STOCK);
    await new Promise((resolve) => setTimeout(resolve, 15));
  }
  $("verdict").textContent = promised > STOCK
    ? `${promised - STOCK} buyers were promised a lamp that does not exist`
    : `Exactly the ${STOCK} that exist. ${BUYERS - promised} buyers were told no`;
}

function showCounters(state) {
  const difference = state.reserved - state.real_reserved;
  $("counter").textContent = state.reserved;
  $("real").textContent = state.real_reserved;
  $("difference").textContent = difference;
  $("difference").classList.toggle("wrong", difference !== 0);
}

function showHolds(state) {
  const held = state.reservations.filter((reservation) => reservation.status === "held");
  const free = state.on_hand - state.reserved;
  $("shelf").replaceChildren(...[["sold", state.sold], ["held", state.reserved], ["free", free]]
    .flatMap(([name, count]) => Array.from({ length: count }, () => {
      const lamp = document.createElement("i");
      lamp.className = name;
      return lamp;
    })));
  const wait = held.length ? `. The next hold ends in ${held[0].seconds} s` : "";
  $("holds-text").textContent = `${state.sold} sold, ${state.reserved} held, ${free} back on the shelf${wait}`;
  $("pay").disabled = $("cancel").disabled = held.length === 0;
  $("holds").hidden = false;
  showCounters(state);
  return held;
}

async function watch() {
  clearTimeout(timer);
  const current = code;
  if (!current) return;
  try {
    const state = await call(`/demo/guarded/${current}`);
    if (current === code && showHolds(state).length > 0) timer = setTimeout(watch, 1000);
  } catch (error) {
    $("holds-text").textContent = error.message;
  }
}

async function end(action) {
  $("pay").disabled = $("cancel").disabled = true;
  try {
    const held = showHolds(await call(`/demo/guarded/${code}`));
    $("pay").disabled = $("cancel").disabled = true;
    if (held.length > 0) {
      const id = held[0].id;
      await call(`/api/reservations/${id}/${action}`, { method: "POST", headers: { "Idempotency-Key": `demo-${action}-${id}` } });
    }
  } catch (error) {
    $("holds-text").textContent = error.message; // for example: it expired a moment ago
  }
  await watch();
}

async function run() {
  clear();
  const controls = document.querySelectorAll(".controls button, .controls input");
  controls.forEach((control) => { control.disabled = true; });
  $("verdict").textContent = "Starting four processes...";
  try {
    const sale = await call(`/demo/${mode()}/rush`, { method: "POST" });
    await replay(sale.buyers);
    showCounters(sale.state);
    if (mode() === "guarded") {
      code = sale.code;
      await watch();
    }
  } catch (error) {
    $("verdict").textContent = error.message;
  } finally {
    controls.forEach((control) => { control.disabled = false; });
  }
}

$("run").addEventListener("click", run);
$("pay").addEventListener("click", () => end("confirm"));
$("cancel").addEventListener("click", () => end("release"));
document.querySelectorAll("input[name=mode]").forEach((input) => input.addEventListener("change", clear));
clear();
