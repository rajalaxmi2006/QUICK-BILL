const $ = (id) => document.getElementById(id);
let cart = [],
  total = 0,
  busy = false;
const say = (t) => ($("msg").textContent = t);
const rs = (p) => (p / 100).toFixed(2);
const paise = (v) => Math.round((+v || 0) * 100);
const pct = (v) => Math.min(100, Math.max(0, +v || 0));
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => `&#${c.charCodeAt(0)};`);
function add(p) {
  const row = cart.find((r) => r.p.id == p.id);
  if ((row ? row.qty : 0) >= +p.stock) return say("No more stock: " + p.name);
  row ? row.qty++ : cart.push({ p, qty: 1, disc: 0 });
  say("");
  draw();
}
function matches() {
  const q = $("search").value.trim().toLowerCase();
  return PRODUCTS.filter((p) =>
    [p.name, p.sku, p.barcode].some((v) => v.toLowerCase().includes(q)),
  );
}
function list() {
  $("results").innerHTML =
    matches()
      .map(
        (p) =>
          `<button data-add="${p.id}">${esc(p.name)}<small>₹${p.selling_price} | stock <span class="${p.stock <= 5 ? "err" : ""}">${p.stock}</span></small></button>`,
      )
      .join("") || "No product found.";
}
function draw() {
  let sub = 0,
    off = 0,
    tax = 0;
  const d = pct($("disc").value);
  $("cart").innerHTML = cart
    .map((r, i) => {
      const gross = paise(r.p.selling_price) * r.qty;
      let net = gross - Math.round((gross * r.disc) / 100);
      net -= Math.round((net * d) / 100);
      const g = Math.round((net * r.p.gst) / 100);
      sub += gross;
      off += gross - net;
      tax += g;
      return `<tr><td>${esc(r.p.name)}</td><td><button data-q="${i}" data-n="-1">−</button> ${r.qty} <button data-q="${i}" data-n="1">+</button></td><td><input data-d="${i}" type="number" min="0" max="100" value="${r.disc}"></td><td>₹${rs(net + g)}</td><td><button data-x="${i}">Remove</button></td></tr>`;
    })
    .join("");
  total = sub - off + tax;
  $("totals").innerHTML =
    `Subtotal ₹${rs(sub)}<br>Discount ₹${rs(off)}<br>GST ₹${rs(tax)}<h2>Total ₹${rs(total)}</h2>`;
}
function balance() {
  const paid =
    paise($("cash").value) + paise($("upi").value) + paise($("card").value);
  $("balance").textContent =
    paid < total
      ? "Remaining ₹" + rs(total - paid)
      : "Change ₹" + rs(paid - total);
  $("confirm").disabled =
    busy || paid < total || paid - total > paise($("cash").value);
}
function openPay() {
  if (!cart.length) return say("Cart is empty.");
  $("due").textContent = rs(total);
  $("cash").value = rs(total);
  $("upi").value = $("card").value = "";
  balance();
  $("modal").showModal();
  $("cash").select();
}
function clearCart() {
  cart = [];
  $("disc").value = 0;
  draw();
}
function hold() {
  if (!cart.length) return;
  if (localStorage.held)
    return say("A bill is already held. Retrieve it first.");
  localStorage.held = JSON.stringify({ cart, d: $("disc").value });
  clearCart();
  say("Bill held.");
}
function recall() {
  if (!localStorage.held) return say("No held bill.");
  if (cart.length) return say("Clear or finish this bill first.");
  const h = JSON.parse(localStorage.held);
  cart = h.cart.flatMap((r) => {
    const p = PRODUCTS.find((x) => x.id == r.p.id);
    return p && +p.stock
      ? [{ p, qty: Math.min(r.qty, p.stock), disc: r.disc }]
      : [];
  });
  $("disc").value = h.d;
  delete localStorage.held;
  draw();
  say("");
}
async function checkout() {
  busy = true;
  $("confirm").disabled = true;
  try {
    const res = await fetch("checkout.php", {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF": CSRF },
      body: JSON.stringify({
        items: cart.map((r) => ({ id: r.p.id, qty: r.qty, disc: r.disc })),
        disc: $("disc").value,
        expected: total,
        pay: {
          cash: $("cash").value,
          upi: $("upi").value,
          card: $("card").value,
        },
      }),
    });
    const out = await res.json();
    if (!res.ok) throw Error(out.error);
    localStorage.last = out.id;
    location.href = "receipt.php?id=" + out.id;
  } catch (err) {
    $("modal").close();
    say(err.message);
    busy = false;
  }
}
document.addEventListener("click", (ev) => {
  const b = ev.target.closest("button");
  if (!b) return;
  if (b.dataset.add) add(PRODUCTS.find((p) => p.id == b.dataset.add));
  if (b.dataset.q) {
    const r = cart[b.dataset.q],
      n = r.qty + +b.dataset.n;
    if (n >= 1 && n <= +r.p.stock) r.qty = n;
    draw();
  }
  if (b.dataset.x) {
    cart.splice(b.dataset.x, 1);
    draw();
  }
});
$("cart").onchange = (ev) => {
  cart[ev.target.dataset.d].disc = pct(ev.target.value);
  draw();
};
$("disc").oninput = draw;
$("search").oninput = list;
["cash", "upi", "card"].forEach((i) => ($(i).oninput = balance));
$("pay").onclick = openPay;
$("hold").onclick = hold;
$("recall").onclick = recall;
$("clear").onclick = clearCart;
$("close").onclick = () => $("modal").close();
$("confirm").onclick = checkout;
$("barcode").onkeydown = (ev) => {
  if (ev.key !== "Enter") return;
  const p = PRODUCTS.find((x) => x.barcode === $("barcode").value.trim());
  p ? add(p) : say("Unknown barcode.");
  $("barcode").value = "";
};
$("search").onkeydown = (ev) => {
  const p = matches()[0];
  if (ev.key === "Enter" && p) add(p);
};
document.addEventListener("keydown", (ev) => {
  const keys = {
    F1: () => $("search").focus(),
    F2: () => $("barcode").focus(),
    F3: () => $("disc").select(),
    F4: openPay,
    F5: hold,
    F6: recall,
    F8: clearCart,
    F9: () =>
      localStorage.last
        ? (location.href = "receipt.php?id=" + localStorage.last)
        : say("No receipt yet."),
  };
  if (keys[ev.key]) {
    ev.preventDefault();
    if (!$("modal").open) keys[ev.key]();
  }
});
list();
draw();
