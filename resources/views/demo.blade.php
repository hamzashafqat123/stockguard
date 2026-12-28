<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>StockGuard - 60 buyers, 12 lamps</title>
  <link rel="icon" href="data:,">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Instrument+Serif&family=Inter+Tight:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/demo.css">
</head>
<body>
  <header class="top">
    <div>
      <h1>StockGuard</h1>
      <p class="tagline">Twelve lamps, sixty buyers, four processes selling at the same moment. Nobody may be promised a lamp that does not exist.</p>
    </div>
    <nav><a href="/docs/api">API docs</a><a href="/api/audit">Audit</a></nav>
  </header>

  <main>
    <section class="controls" aria-label="Controls">
      <fieldset class="modes">
        <legend>Reservation code</legend>
        <label><input type="radio" name="mode" value="guarded" checked><span>Guarded</span></label>
        <label><input type="radio" name="mode" value="unsafe"><span>Unsafe: read, then write</span></label>
      </fieldset>
      <div class="actions"><button type="button" id="run">Open the sale</button></div>
    </section>

    <section class="sale" id="sale" aria-label="Sale">
      <div>
        <p class="label">Lamps promised to buyers</p>
        <p class="amount" id="promised">-</p>
        <p class="verdict" id="verdict" role="status">12 lamps are on the shelf</p>
      </div>
      <div>
        <div class="buyers" id="buyers" role="img" aria-label="The 60 buyers, in the order they were answered"></div>
        <p class="keys">
          <span style="--key: var(--teal)">Got a lamp</span>
          <span style="--key: #d4cec2">Sold out</span>
          <span style="--key: var(--coral)">Promised a lamp that does not exist</span>
        </p>
      </div>
    </section>

    <section class="holds" id="holds" aria-label="Reservations" hidden>
      <div>
        <p class="label" id="holds-text" role="status"></p>
        <div class="shelf" id="shelf" aria-hidden="true"></div>
      </div>
      <div class="actions">
        <button type="button" class="quiet" id="cancel">One cancels</button>
        <button type="button" class="quiet" id="pay">One pays</button>
      </div>
    </section>

    <table>
      <thead><tr><th>Audit</th><th>Counter</th><th id="source">Rebuilt from the ledger</th><th>Difference</th></tr></thead>
      <tbody><tr><td>Lamps reserved</td><td id="counter">-</td><td id="real">-</td><td id="difference">-</td></tr></tbody>
    </table>
    <p class="about" id="about"></p>
  </main>

  <footer>
    <span>The unsafe code exists only in this demo and keeps its own tables. The API is always guarded.</span>
    <span>Hamza Shafqat &middot; <a href="https://hamza-shafqat.pages.dev">hamza-shafqat.pages.dev</a></span>
  </footer>

  <script src="/demo.js"></script>
</body>
</html>
