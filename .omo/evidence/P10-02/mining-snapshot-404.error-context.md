# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: e2e-critical.spec.ts >> critical cashier and admin flows on the vps profile >> mining snapshot page renders without running an analysis
- Location: tests\playwright\e2e-critical.spec.ts:366:5

# Error details

```
Error: mining snapshot page HTTP status

expect(received).toBe(expected) // Object.is equality

Expected: 200
Received: 404
```

# Page snapshot

```yaml
- main [ref=f2e2]:
  - paragraph [aria-hidden] [ref=f2e3]: "404"
  - heading "Halaman Tidak Ditemukan" [level=1] [ref=f2e4]
  - paragraph [ref=f2e5]: Maaf, halaman yang Anda cari tidak tersedia atau sudah tidak berlaku.
  - navigation "Pilihan tindakan" [ref=f2e6]:
    - link "Masuk Kasir" [ref=f2e7] [cursor=pointer]:
      - /url: http://127.0.0.1:8010/kasir/login
```

# Test source

```ts
  270 | 
  271 |         await expect(cashierPage.locator('.order-show__status-area')).toContainText('Selesai', { timeout: 20_000 });
  272 |         await cashier.close();
  273 |     });
  274 | 
  275 |     test('pay-later order accepts a partial payment and updates the remaining balance', async ({ page }) => {
  276 |         const customerName = `P10 Piutang ${RUN_ID}`;
  277 |         await createCashierOrder(page, customerName, 'pay_later');
  278 | 
  279 |         await page.goto(appUrl('/kasir/piutang'), { waitUntil: 'domcontentloaded' });
  280 |         await expect(page.getByRole('heading', { name: 'Piutang', level: 1 })).toBeVisible();
  281 | 
  282 |         await page.getByPlaceholder('Cari ID pesanan, pelanggan, atau telepon').fill(customerName);
  283 |         await page.getByRole('button', { name: /^Cari$/ }).click();
  284 | 
  285 |         const row = page.locator('.receivables-table tbody tr').filter({ hasText: customerName }).first();
  286 |         await expect(row).toBeVisible({ timeout: 20_000 });
  287 |         const cells = row.locator('td');
  288 | 
  289 |         const total = parseRupiah(await cells.nth(2).innerText());
  290 |         const paidBefore = parseRupiah(await cells.nth(3).innerText());
  291 |         const remainingBefore = parseRupiah(await cells.nth(4).innerText());
  292 |         expect(total).toBeGreaterThan(1);
  293 |         expect(paidBefore).toBe(0);
  294 |         expect(remainingBefore).toBe(total);
  295 |         await expect(row).toContainText('Belum Lunas');
  296 | 
  297 |         const orderCode = (await cells.nth(0).locator('.history-table__code').innerText()).trim();
  298 |         const partial = Math.max(1, Math.floor(total / 2));
  299 |         expect(partial).toBeLessThan(total);
  300 | 
  301 |         await row.locator('.receivable-row__toggle').click();
  302 |         const desktopDetails = page.locator('.receivables-table-wrap .receivable-details');
  303 |         await expect(desktopDetails).toBeVisible();
  304 |         await desktopDetails.getByRole('button', { name: 'Catat Pembayaran' }).click();
  305 | 
  306 |         const paymentModal = page.locator('.payment-modal');
  307 |         await expect(paymentModal).toBeVisible();
  308 |         await paymentModal.locator('input.cashier-input').first().fill(String(partial));
  309 |         await paymentModal.getByRole('button', { name: 'Simpan Pembayaran' }).click();
  310 |         await expect(paymentModal).toBeHidden({ timeout: 20_000 });
  311 | 
  312 |         const paidRow = page.locator('.receivables-table tbody tr').filter({ hasText: orderCode }).first();
  313 |         await expect(paidRow).toBeVisible();
  314 |         await expect.poll(async () => parseRupiah(await paidRow.locator('td').nth(3).innerText())).toBe(partial);
  315 |         expect(parseRupiah(await paidRow.locator('td').nth(4).innerText())).toBe(total - partial);
  316 |         await expect(paidRow).toContainText('Belum Lunas');
  317 | 
  318 |         const paidToggle = paidRow.locator('.receivable-row__toggle');
  319 |         if ((await paidToggle.getAttribute('aria-expanded')) !== 'true') {
  320 |             await paidToggle.click();
  321 |         }
  322 |         const details = page.locator('.receivables-table-wrap .receivable-details');
  323 |         await expect(details).toBeVisible();
  324 |         expect(parseRupiah(await details.locator('.receivable-details__amount').first().innerText())).toBe(partial);
  325 |     });
  326 | 
  327 |     test('sales export downloads a real XLSX attachment', async ({ page }) => {
  328 |         await loginAdmin(page);
  329 |         await page.goto(appUrl('/admin/ekspor-laporan'), { waitUntil: 'domcontentloaded' });
  330 |         await page.waitForURL(/\/admin\/ekspor-laporan/);
  331 | 
  332 |         const downloadButtons = page.getByRole('button', { name: 'Download Excel' });
  333 |         await expect(downloadButtons).toHaveCount(4, { timeout: 20_000 });
  334 |         await expect(page.getByText('Penjualan', { exact: true }).first()).toBeVisible();
  335 | 
  336 |         let exportResponseStatus: number | null = null;
  337 |         let contentDisposition = '';
  338 | 
  339 |         page.on('response', (response) => {
  340 |             if (!response.url().includes('/exports/')) return;
  341 |             exportResponseStatus = response.status();
  342 |             contentDisposition = response.headers()['content-disposition'] ?? '';
  343 |         });
  344 | 
  345 |         const [download] = await Promise.all([
  346 |             page.waitForEvent('download', { timeout: 60_000 }),
  347 |             downloadButtons.first().click(),
  348 |         ]);
  349 | 
  350 |         expect(await download.failure()).toBeNull();
  351 |         expect(download.suggestedFilename()).toMatch(/^penjualan_\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.xlsx$/);
  352 | 
  353 |         // `content-disposition` and the ZIP/XLSX magic bytes prove this is a
  354 |         // real attachment, not an HTML error page saved with an xlsx name.
  355 |         expect(exportResponseStatus).toBe(200);
  356 |         expect(contentDisposition.toLowerCase()).toContain('attachment');
  357 |         expect(contentDisposition).toContain('.xlsx');
  358 | 
  359 |         const downloadedPath = await download.path();
  360 |         expect(downloadedPath).not.toBeNull();
  361 |         const bytes = fs.readFileSync(downloadedPath as string);
  362 |         expect(bytes.subarray(0, 2).toString('latin1')).toBe('PK');
  363 |         expect(bytes.length).toBeGreaterThan(1000);
  364 |     });
  365 | 
  366 |     test('mining snapshot page renders without running an analysis', async ({ page }) => {
  367 |         await loginAdmin(page);
  368 |         const response = await page.goto(appUrl('/admin/snapshot-data-mining'), { waitUntil: 'domcontentloaded' });
  369 |         expect(response, 'no HTTP response for the mining snapshot page').not.toBeNull();
> 370 |         expect(response!.status(), 'mining snapshot page HTTP status').toBe(200);
      |                                                                        ^ Error: mining snapshot page HTTP status
  371 |         await page.waitForURL(/\/admin\/snapshot-data-mining/);
  372 | 
  373 |         await expect(page.getByText('Snapshot Data Mining', { exact: true }).first()).toBeVisible();
  374 |         await expect(page.getByText('Tampilan hanya-baca untuk snapshot data mining', { exact: false })).toBeVisible();
  375 | 
  376 |         const emptyState = page.getByText('Belum ada snapshot data mining', { exact: true });
  377 |         const summaryHeading = page.getByText('Ringkasan', { exact: true });
  378 |         await expect(emptyState.or(summaryHeading).first()).toBeVisible();
  379 |     });
  380 | });
  381 | 
```