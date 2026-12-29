/* Public shopping client. Credentials stay in memory and are never put in a URL. */
(() => {
  'use strict';
  document.querySelectorAll('[data-wacc-api]').forEach((root) => {
    const base = root.dataset.waccApi;
    const browseOnly = root.dataset.waccBrowseOnly === 'true';
    const status = root.querySelector('.wacc-status');
    const products = root.querySelector('.wacc-products');
    const cartView = root.querySelector('.wacc-cart');
    const checkout = root.querySelector('.wacc-checkout');
    const more = root.querySelector('.wacc-more');
    let cart = null;
    let token = null;
    let revision = null;
    let page = 1;
    let query = '';
    let busy = false;
    let searchSequence = 0;

    const node = (tag, text, className) => {
      const element = document.createElement(tag);
      if (text !== undefined) element.textContent = text;
      if (className) element.className = className;
      return element;
    };
    const attributes = (product) => Object.entries(product.attributes || {}).map(([key, value]) => `${key.replace(/^pa_/, '')}: ${Array.isArray(value) ? value.join(', ') : value}`).join(' · ');
    const price = (product) => product.price.amount === null ? 'Price unavailable' : `${product.price.is_minimum ? 'From ' : ''}${product.price.currency} ${product.price.amount}`;
    const message = (text, error = false) => {
      status.textContent = text;
      status.classList.toggle('wacc-error', error);
      status.setAttribute('role', error ? 'alert' : 'status');
    };
    const request = async (path, method = 'GET', body, privateCart = false) => {
      const headers = { Accept: 'application/json' };
      if (body !== undefined) headers['Content-Type'] = 'application/json';
      if (privateCart) headers.Authorization = `Bearer ${token}`;
      if (privateCart && method !== 'GET') headers['If-Match'] = revision;
      let url = new URL(base);
      if (url.searchParams.has('rest_route')) {
        const relative = new URL(path, 'https://wacc.invalid/');
        url.searchParams.set('rest_route', `${url.searchParams.get('rest_route').replace(/\/$/, '')}${relative.pathname}`);
        relative.searchParams.forEach((value, key) => url.searchParams.set(key, value));
      } else url = new URL(path, base.endsWith('/') ? base : `${base}/`);
      const response = await fetch(url, {
        method, headers, credentials: 'omit', cache: 'no-store',
        body: body === undefined ? undefined : JSON.stringify(body),
      });
      const data = await response.json();
      if (!response.ok) {
        const error = new Error(data.message || 'The store could not complete this request.');
        error.status = response.status;
        throw error;
      }
      return { data, etag: response.headers.get('ETag') };
    };
    const updateButtons = () => {
      root.querySelectorAll('[data-cart-action]').forEach((button) => { button.disabled = browseOnly || busy || button.dataset.unavailable === 'true'; });
      checkout.disabled = browseOnly || busy || !cart || cart.state !== 'active' || cart.items.length === 0;
    };
    const saveCart = ({ data, etag }) => {
      cart = data;
      if (data.token) token = data.token;
      revision = etag || `"${data.revision}"`;
      renderCart();
    };
    const withCart = async (operation) => {
      if (busy || browseOnly) return;
      busy = true;
      updateButtons();
      try {
        if (!cart || cart.state !== 'active') saveCart(await request('carts', 'POST'));
        await operation();
      } catch (error) {
        if (error.status === 401) {
          cart = null; token = null; revision = null; renderCart();
        } else if (error.status === 409 || error.status === 412) {
          try { saveCart(await request(`carts/${cart.id}`, 'GET', undefined, true)); } catch (_) { /* Original error remains visible. */ }
        }
        message(error.message, true);
      } finally {
        busy = false;
        updateButtons();
      }
    };
    const setItems = async (items) => {
      saveCart(await request(`carts/${cart.id}/items`, 'PUT', { items }, true));
    };
    const add = (product, quantity) => withCart(async () => {
      const items = cart.items.map((item) => ({ product_id: item.product_id, quantity: item.quantity }));
      const existing = items.find((item) => item.product_id === product.id);
      if (existing) existing.quantity += quantity;
      else items.push({ product_id: product.id, quantity });
      await setItems(items);
      message(`${product.name} added to your selection.`);
    });
    function renderCart() {
      cartView.replaceChildren();
      if (!cart || !cart.items.length) cartView.append(node('p', 'Your selection is empty.'));
      else cart.items.forEach((item) => {
        const row = node('div', undefined, 'wacc-cart-item');
        row.append(node('strong', item.product ? item.product.name : 'Unavailable product'));
        if (item.product) row.append(node('small', attributes(item.product)));
        row.append(node('p', `${item.quantity} × ${item.product ? price(item.product) : 'Unavailable'}`));
        const remove = node('button', 'Remove', 'wacc-secondary');
        remove.type = 'button';
        remove.dataset.cartAction = 'remove';
        remove.addEventListener('click', () => withCart(async () => {
          await setItems(cart.items.filter((line) => line.product_id !== item.product_id).map((line) => ({ product_id: line.product_id, quantity: line.quantity })));
          message('Selection updated.');
        }));
        row.append(remove);
        cartView.append(row);
      });
      updateButtons();
    }
    function card(product) {
      const card = node('article', undefined, 'wacc-product');
      card.append(node('h2', product.name), node('p', price(product), 'wacc-price'), node('p', product.description));
      if (attributes(product)) card.append(node('small', attributes(product)));
      const choices = node('div');
      let selected = product;
      const label = node('label', 'Quantity');
      const quantity = node('input');
      quantity.type = 'number'; quantity.min = '1'; quantity.max = '99'; quantity.value = '1';
      label.append(quantity);
      const addButton = node('button', 'Add to selection');
      addButton.type = 'button'; addButton.dataset.cartAction = 'add';
      addButton.dataset.unavailable = String(!product.can_add);
      addButton.disabled = browseOnly || !product.can_add || busy;
      addButton.addEventListener('click', () => {
        const value = Number(quantity.value);
        if (!Number.isInteger(value) || value < 1 || value > 99) { message('Choose a quantity from 1 to 99.', true); return; }
        add(selected, value);
      });
      if (product.type === 'variable') {
        selected = null;
        const select = node('select');
        select.setAttribute('aria-label', `Choose a variant of ${product.name}`);
        select.append(new Option('Choose an exact variant', ''));
        const variants = new Map();
        const load = node('button', 'Load variants', 'wacc-secondary');
        load.type = 'button';
        let variantPage = 1;
        load.addEventListener('click', async () => {
          load.disabled = true;
          try {
            const { data } = await request(`products/${product.id}/variations?page=${variantPage}`);
            data.products.forEach((variant) => {
              variants.set(String(variant.id), variant);
              const option = new Option(`${attributes(variant)} — ${price(variant)}${variant.can_add ? '' : ' (unavailable)'}`, String(variant.id));
              option.disabled = !variant.can_add;
              select.append(option);
            });
            variantPage += 1;
            load.hidden = variantPage > data.pages;
            load.textContent = 'Load more variants';
            message(data.products.length ? 'Choose a variant, then add it to your selection.' : 'No available variants on this page.');
          } catch (error) { message(error.message, true); }
          finally { load.disabled = false; }
        });
        select.addEventListener('change', () => {
          selected = variants.get(select.value) || null;
          addButton.dataset.unavailable = String(!selected || !selected.can_add);
          updateButtons();
        });
        choices.append(select, load);
      } else if (!product.can_add) choices.append(node('p', 'Currently unavailable through this interface.'));
      card.append(choices, label, addButton);
      return card;
    }
    async function search(reset) {
      const sequence = ++searchSequence;
      const requestedPage = reset ? 1 : page + 1;
      more.disabled = true;
      message('Searching the catalogue…');
      try {
        const { data } = await request(`products?search=${encodeURIComponent(query)}&page=${requestedPage}`);
        if (sequence !== searchSequence) return;
        if (reset) products.replaceChildren();
        data.products.forEach((product) => products.append(card(product)));
        page = requestedPage;
        more.hidden = page >= data.pages;
        message(data.total ? `${data.total} product(s) found.` : 'No products found. Try a shorter search.');
      } catch (error) { if (sequence === searchSequence) message(error.message, true); }
      finally { if (sequence === searchSequence) more.disabled = false; }
    }
    root.querySelector('.wacc-search').addEventListener('submit', (event) => {
      event.preventDefault();
      query = new FormData(event.currentTarget).get('search').trim();
      search(true);
    });
    more.addEventListener('click', () => search(false));
    checkout.addEventListener('click', () => withCart(async () => {
      const { data } = await request(`carts/${cart.id}/checkout`, 'POST', undefined, true);
      const url = new URL(data.checkout_url);
      if (url.origin !== new URL(base).origin) throw new Error('The checkout link has an unexpected destination.');
      window.location.assign(url.href);
    }));
    search(true);
  });
})();
