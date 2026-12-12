"use strict";

/* =========================================
   QUICKBILL POS - MAIN JAVASCRIPT
========================================= */

const $ = (selector) => document.querySelector(selector);

const rupees = (paise) => (paise / 100).toFixed(2);

const toPaise = (value) => {
  const number = Number(value);

  if (!Number.isFinite(number)) return 0;

  return Math.round(number * 100);
};

const formatMoney = (paise) => "₹" + rupees(paise);

/* =========================================
   ELEMENTS
========================================= */

const searchInput = $("#search");
const barcodeInput = $("#barcode");
const results = $("#results");
const cartBody = $("#cart");

const billDiscountInput = $("#bill-disc");

const subtotalElement = $("#sub");
const discountElement = $("#discount");
const taxElement = $("#tax");
const totalElement = $("#total");

const paymentModal = $("#modal");
const cardModal = $("#cardModal");

const cashInput = $("#cash");
const upiInput = $("#upi");
const cardInput = $("#card");

const dueElement = $("#due");
const remainingElement = $("#remaining");
const changeElement = $("#change");

const confirmButton = $("#confirm");

let cart = [];
let billTotals = {
  subtotal: 0,
  discount: 0,
  gst: 0,
  total: 0,
};

/* =========================================
   NOTIFICATION
========================================= */

function say(message, type = "success") {
  let notification = $("#msg");

  if (!notification) {
    notification = document.createElement("div");

    notification.id = "msg";

    const heading = $(".pos-heading");

    if (heading) {
      heading.after(notification);
    } else {
      document.body.prepend(notification);
    }
  }

  notification.textContent = message;

  notification.className = "pos-message " + type;

  notification.style.display = "block";

  clearTimeout(notification.timer);

  notification.timer = setTimeout(() => {
    notification.style.display = "none";
  }, 3000);
}

/* =========================================
   PRODUCT SEARCH
========================================= */

function searchProducts(query = "") {
  if (!results) return;

  const value = query.trim().toLowerCase();

  const matches = PRODUCTS.filter((product) => {
    return (
      product.name.toLowerCase().includes(value) ||
      product.sku.toLowerCase().includes(value) ||
      product.barcode.toLowerCase().includes(value)
    );
  }).slice(0, 30);

  results.innerHTML = "";

  if (!matches.length) {
    results.innerHTML = `
            <div class="no-products">
                No matching products found.
            </div>
        `;

    return;
  }

  matches.forEach((product) => {
    const item = document.createElement("div");

    item.className = "pos-product-item";

    item.innerHTML = `
            <div class="product-item-info">
                <strong>${escapeHTML(product.name)}</strong>
                <span>SKU: ${escapeHTML(product.sku)}</span>
                <small>
                    Barcode: ${escapeHTML(product.barcode)}
                    · Stock: ${product.stock}
                </small>
            </div>

            <div class="product-item-price">
                <strong>${formatMoney(toPaise(product.selling_price))}</strong>

                <button
                    type="button"
                    data-add="${product.id}"
                    ${Number(product.stock) <= 0 ? "disabled" : ""}>
                    Add
                </button>
            </div>
        `;

    results.appendChild(item);
  });
}

function escapeHTML(value) {
  return String(value).replace(/[&<>"']/g, (character) => {
    const entities = {
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#039;",
    };

    return entities[character];
  });
}

/* =========================================
   ADD PRODUCT
========================================= */

function addProduct(productId) {
  const product = PRODUCTS.find(
    (item) => Number(item.id) === Number(productId),
  );

  if (!product) {
    say("Product not found.", "error");
    return;
  }

  if (Number(product.stock) <= 0) {
    say("This product is out of stock.", "error");
    return;
  }

  const existing = cart.find((item) => Number(item.id) === Number(product.id));

  if (existing) {
    if (existing.qty >= Number(product.stock)) {
      say("Not enough stock available.", "error");
      return;
    }

    existing.qty++;
  } else {
    cart.push({
      id: Number(product.id),
      name: product.name,
      sku: product.sku,
      price: Number(product.selling_price),
      gst: Number(product.gst),
      stock: Number(product.stock),
      qty: 1,
      discount: 0,
    });
  }

  drawCart();

  say(product.name + " added to cart.");
}

/* =========================================
   REMOVE PRODUCT
========================================= */

function removeProduct(productId) {
  cart = cart.filter((item) => Number(item.id) !== Number(productId));

  drawCart();
}

/* =========================================
   UPDATE QUANTITY
========================================= */

function updateQuantity(productId, quantity) {
  const item = cart.find((product) => Number(product.id) === Number(productId));

  if (!item) return;

  const qty = Math.floor(Number(quantity));

  if (!Number.isFinite(qty) || qty < 1) {
    say("Quantity must be at least 1.", "error");
    drawCart();
    return;
  }

  if (qty > item.stock) {
    say("Available stock: " + item.stock, "error");
    drawCart();
    return;
  }

  item.qty = qty;

  drawCart();
}

/* =========================================
   ITEM DISCOUNT
========================================= */

function updateItemDiscount(productId, discount) {
  const item = cart.find((product) => Number(product.id) === Number(productId));

  if (!item) return;

  const value = Number(discount);

  if (!Number.isFinite(value)) return;

  item.discount = Math.max(0, Math.min(100, value));

  drawCart();
}

/* =========================================
   CALCULATE TOTALS
========================================= */

function calculateTotals() {
  let subtotal = 0;
  let itemDiscount = 0;
  let gst = 0;

  cart.forEach((item) => {
    const gross = toPaise(item.price) * item.qty;

    const discount = Math.round((gross * item.discount) / 100);

    const taxable = gross - discount;

    const productGst = Math.round((taxable * item.gst) / 100);

    subtotal += gross;
    itemDiscount += discount;
    gst += productGst;
  });

  const billDiscountRate = Math.max(
    0,
    Math.min(100, Number(billDiscountInput.value) || 0),
  );

  const billDiscount = Math.round(
    ((subtotal - itemDiscount) * billDiscountRate) / 100,
  );

  const finalDiscount = itemDiscount + billDiscount;

  const finalGst = cart.reduce((sum, item) => {
    const gross = toPaise(item.price) * item.qty;

    const itemDisc = Math.round((gross * item.discount) / 100);

    const billShare = Math.round(((gross - itemDisc) * billDiscountRate) / 100);

    const taxable = gross - itemDisc - billShare;

    return sum + Math.round((taxable * item.gst) / 100);
  }, 0);

  const total = subtotal - finalDiscount + finalGst;

  billTotals = {
    subtotal,
    discount: finalDiscount,
    gst: finalGst,
    total,
  };

  return billTotals;
}

/* =========================================
   DRAW CART
========================================= */

function drawCart() {
  if (!cartBody) return;

  cartBody.innerHTML = "";

  if (!cart.length) {
    cartBody.innerHTML = `
            <tr>
                <td colspan="5" class="empty-cart">
                    <p>Your cart is empty</p>
                    <span>Add products to start billing.</span>
                </td>
            </tr>
        `;
  } else {
    cart.forEach((item) => {
      const gross = toPaise(item.price) * item.qty;

      const discount = Math.round((gross * item.discount) / 100);

      const amount = gross - discount;

      const row = document.createElement("tr");

      row.innerHTML = `
                <td>
                    <strong>${escapeHTML(item.name)}</strong>

                    <small>${escapeHTML(item.sku)}</small>

                    <input
                        type="number"
                        min="0"
                        max="100"
                        step="0.01"
                        value="${item.discount}"
                        data-d="${item.id}"
                        title="Item discount percentage">
                </td>

                <td>
                    <input
                        type="number"
                        min="1"
                        max="${item.stock}"
                        value="${item.qty}"
                        data-q="${item.id}">
                </td>

                <td>${formatMoney(toPaise(item.price))}</td>

                <td>${formatMoney(amount)}</td>

                <td>
                    <button
                        type="button"
                        data-x="${item.id}"
                        aria-label="Remove product">
                        &times;
                    </button>
                </td>
            `;

      cartBody.appendChild(row);
    });
  }

  const totals = calculateTotals();

  subtotalElement.textContent = formatMoney(totals.subtotal);
  discountElement.textContent = formatMoney(totals.discount);
  taxElement.textContent = formatMoney(totals.gst);
  totalElement.textContent = formatMoney(totals.total);
}

/* =========================================
   CART EVENT HANDLING
========================================= */

document.addEventListener("click", (event) => {
  const addButton = event.target.closest("[data-add]");

  if (addButton) {
    addProduct(addButton.dataset.add);
    return;
  }

  const removeButton = event.target.closest("[data-x]");

  if (removeButton) {
    removeProduct(removeButton.dataset.x);
  }
});

cartBody.addEventListener("change", (event) => {
  if (event.target.dataset.q) {
    updateQuantity(event.target.dataset.q, event.target.value);
  }

  if (event.target.dataset.d) {
    updateItemDiscount(event.target.dataset.d, event.target.value);
  }
});

/* =========================================
   SEARCH EVENTS
========================================= */

searchInput.addEventListener("input", () => {
  searchProducts(searchInput.value);
});

barcodeInput.addEventListener("keydown", (event) => {
  if (event.key !== "Enter") return;

  event.preventDefault();

  const barcode = barcodeInput.value.trim();

  if (!barcode) return;

  const product = PRODUCTS.find((item) => String(item.barcode) === barcode);

  if (product) {
    addProduct(product.id);

    barcodeInput.value = "";
  } else {
    say("Barcode not found: " + barcode, "error");
  }
});

/* =========================================
   BILL DISCOUNT
========================================= */

billDiscountInput.addEventListener("input", () => {
  const value = Number(billDiscountInput.value);

  if (value > 100) {
    billDiscountInput.value = 100;
  }

  if (value < 0) {
    billDiscountInput.value = 0;
  }

  drawCart();
});

/* =========================================
   CLEAR CART
========================================= */

function clearCart() {
  if (!cart.length) return;

  if (!confirm("Clear the current bill?")) return;

  cart = [];

  billDiscountInput.value = 0;

  drawCart();

  say("Cart cleared.");
}

$("#clear").addEventListener("click", clearCart);

/* =========================================
   HOLD BILL
========================================= */

$("#hold").addEventListener("click", () => {
  if (!cart.length) {
    say("There is no bill to hold.", "error");
    return;
  }

  const heldBills = JSON.parse(localStorage.getItem("quickbill_held") || "[]");

  heldBills.push({
    id: Date.now(),
    cart,
    billDiscount: billDiscountInput.value,
  });

  localStorage.setItem("quickbill_held", JSON.stringify(heldBills));

  cart = [];

  billDiscountInput.value = 0;

  drawCart();

  say("Bill held successfully.");
});

/* =========================================
   RETRIEVE BILL
========================================= */

$("#retrieve").addEventListener("click", () => {
  const heldBills = JSON.parse(localStorage.getItem("quickbill_held") || "[]");

  if (!heldBills.length) {
    say("No held bills found.", "error");
    return;
  }

  if (cart.length && !confirm("Replace the current cart?")) {
    return;
  }

  const bill = heldBills.pop();

  cart = bill.cart;

  billDiscountInput.value = bill.billDiscount || 0;

  localStorage.setItem("quickbill_held", JSON.stringify(heldBills));

  drawCart();

  say("Held bill retrieved.");
});

/* =========================================
   PAYMENT MODAL
========================================= */

function openPayment() {
  if (!cart.length) {
    say("Add products before payment.", "error");
    return;
  }

  const totals = calculateTotals();

  if (totals.total <= 0) {
    say("Invalid bill total.", "error");
    return;
  }

  cashInput.value = 0;
  upiInput.value = 0;
  cardInput.value = 0;

  dueElement.textContent = formatMoney(totals.total);

  paymentModal.style.display = "flex";

  updatePaymentBalance();

  generateUpiQR(totals.total);
}

$("#pay").addEventListener("click", openPayment);

/* =========================================
   UPI QR CODE
========================================= */

function generateUpiQR(amountPaise) {
  const qr = $("#upi-qr");

  const label = $("#upi-amount");

  qr.innerHTML = "";

  label.textContent = formatMoney(amountPaise);

  if (typeof QRCode === "undefined") {
    qr.textContent = "QR library unavailable";
    return;
  }

  const amount = rupees(amountPaise);

  const upiURL =
    "upi://pay?pa=merchant@upi&pn=QuickBill&am=" + amount + "&cu=INR";

  new QRCode(qr, {
    text: upiURL,
    width: 160,
    height: 160,
  });
}

/* =========================================
   PAYMENT BALANCE
========================================= */

function updatePaymentBalance() {
  const due = billTotals.total;

  const cash = toPaise(cashInput.value);

  const upi = toPaise(upiInput.value);

  const card = toPaise(cardInput.value);

  const paid = cash + upi + card;

  const remaining = Math.max(0, due - paid);

  const change = Math.max(0, paid - due);

  remainingElement.textContent = formatMoney(remaining);

  changeElement.textContent = formatMoney(change);

  confirmButton.disabled = paid < due || change > cash;

  return {
    cash,
    upi,
    card,
    paid,
    remaining,
    change,
  };
}

[cashInput, upiInput, cardInput].forEach((input) => {
  input.addEventListener("input", updatePaymentBalance);
});

/* =========================================
   PAYMENT CANCEL
========================================= */

function closePayment() {
  paymentModal.style.display = "none";

  cardModal.style.display = "none";
}

document.querySelectorAll("#cancel").forEach((button) => {
  button.addEventListener("click", closePayment);
});

/* =========================================
   DEMO CARD PAYMENT
========================================= */

$("#card-demo-open").addEventListener("click", () => {
  const totals = calculateTotals();

  const cash = toPaise(cashInput.value);

  const upi = toPaise(upiInput.value);

  const remaining = totals.total - cash - upi;

  if (remaining <= 0) {
    say("No card payment amount is required.", "error");
    return;
  }

  $("#card-demo-amount").textContent = formatMoney(remaining);

  $("#card-demo-message").textContent =
    "This is a simulated card transaction. No real payment will occur.";

  cardModal.style.display = "flex";
});

$("#card-demo-cancel").addEventListener("click", () => {
  cardModal.style.display = "none";
});

$("#card-demo-success").addEventListener("click", () => {
  const totals = calculateTotals();

  const cash = toPaise(cashInput.value);

  const upi = toPaise(upiInput.value);

  const remaining = Math.max(0, totals.total - cash - upi);

  cardInput.value = rupees(remaining);

  cardModal.style.display = "none";

  updatePaymentBalance();

  say("Demo card payment successful.");
});

/* =========================================
   CHECKOUT
========================================= */

async function confirmCheckout() {
  const payment = updatePaymentBalance();

  if (payment.remaining > 0) {
    say("Payment amount is incomplete.", "error");
    return;
  }

  if (payment.change > payment.cash) {
    say("Change can only be given from cash.", "error");
    return;
  }

  if (confirmButton.disabled) return;

  confirmButton.disabled = true;

  confirmButton.textContent = "Processing...";

  const payload = {
    items: cart.map((item) => ({
      id: item.id,
      qty: item.qty,
      discount: item.discount,
    })),

    discount: Number(billDiscountInput.value) || 0,

    expected: billTotals.total,

    pay: {
      cash: rupees(payment.cash),
      upi: rupees(payment.upi),
      card: rupees(payment.card),
    },
  };

  try {
    const response = await fetch("checkout.php", {
      method: "POST",

      headers: {
        "Content-Type": "application/json",
        "X-CSRF": CSRF,
      },

      body: JSON.stringify(payload),
    });

    const result = await response.json();

    if (!response.ok || !result.success) {
      throw new Error(result.error || "Checkout failed.");
    }

    say("Sale completed successfully.");

    cart = [];

    localStorage.removeItem("quickbill_held");

    window.location.href = "receipt.php?id=" + encodeURIComponent(result.id);
  } catch (error) {
    console.error(error);

    say(error.message, "error");

    confirmButton.disabled = false;

    confirmButton.textContent = "Confirm Payment";
  }
}

confirmButton.addEventListener("click", confirmCheckout);

/* =========================================
   KEYBOARD SHORTCUTS
========================================= */

document.addEventListener("keydown", (event) => {
  if (event.key === "F1") {
    event.preventDefault();

    searchInput.focus();
  }

  if (event.key === "F2") {
    event.preventDefault();

    barcodeInput.focus();
  }

  if (event.key === "F4") {
    event.preventDefault();

    $("#hold").click();
  }

  if (event.key === "F5") {
    event.preventDefault();

    $("#retrieve").click();
  }

  if (event.key === "F8") {
    event.preventDefault();

    openPayment();
  }

  if (event.key === "Escape") {
    closePayment();
  }
});

/* =========================================
   INITIALIZE POS
========================================= */

searchProducts();

drawCart();

if (window.lucide) {
  lucide.createIcons();
}
