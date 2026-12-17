import { money, fromCzk } from '../site/money';

export function offerWords(box: HTMLElement, key: string, values: Record<string, string | number> = {}): string {
    const words = JSON.parse(box.dataset.words ?? '{}') as Record<string, string>;
    return Object.entries(values).reduce((s, [k, v]) => s.replace(':' + k, String(v)), words[key] ?? '');
}

export const average = (total: number, n: number): string => money(Math.round(total * 100 / n) / 100);

// Compare like with like: all amounts are product totals in the visitor's currency, without delivery.
export function productPrice(prices: number[], n: number, suggestions: number[], smaller?: { mm: number; total: number; select: (mm: number) => void }): string | null {
    const box = document.getElementById('product-price');
    if (!box) return null;
    const part = (name: string) => box.querySelector<HTMLElement>('[data-' + name + ']')!;
    const qty = document.getElementById('param-qty') as HTMLInputElement | null;
    const total = fromCzk(prices[n - 1] ?? 0);
    part('pending').hidden = !!total;
    part('current').hidden = part('shipping').hidden = !total;
    const offer = part('offer');
    offer.hidden = true;
    if (!total) return null;
    const single = fromCzk(prices[0]);
    const saving = single * n - total;
    part('total').textContent = money(total);
    part('average').textContent = n > 1 ? offerWords(box, 'average', { n, unit: average(total, n) }) : '';
    part('saved').textContent = saving > 0.005 ? offerWords(box, 'saved', { saving: money(saving) }) : '';
    if (smaller && fromCzk(smaller.total) < total) {
        part('choose').textContent = offerWords(box, 'smaller', { cm: smaller.mm / 10, total: money(fromCzk(smaller.total)) });
        part('benefit').textContent = offerWords(box, 'resize');
        offer.onclick = () => smaller.select(smaller.mm);
        offer.hidden = false;
        return money(total);
    }
    const next = suggestions.find(k => k > n && prices[k - 1] && fromCzk(prices[k - 1]) / k < total / n - 0.005);
    if (qty && next && next <= Number(qty.max)) {
        const batch = fromCzk(prices[next - 1]);
        part('choose').textContent = offerWords(box, 'choose', { n: next, total: money(batch) });
        part('benefit').textContent = offerWords(box, 'benefit', { unit: average(batch, next), saving: money(next * single - batch) });
        offer.onclick = () => {
            qty.value = String(next);
            qty.dispatchEvent(new Event('input', { bubbles: true }));
            qty.dispatchEvent(new Event('change', { bubbles: true }));
        };
        offer.hidden = false;
    }
    return money(total);
}
