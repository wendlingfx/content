#!/usr/bin/env python3
"""Wendling FX: MARKET / LEVELS charts (1080x1920 PNG): 4-hour candles of the last two weeks with last week's high and low,
yesterday's high and low and this week's open. Data: wendlingfx.com/data/market.json and market-h1.json (from cTrader).
Usage: python3 tools/make_levels.py OUT_DIR [SYMBOL ...]   (default XAUUSD EURUSD BTCUSD). Prints {"sym", "file", "caption"} per chart.
Candles in TradingView's default colours. Levels only, never a buy or sell call."""
import datetime as dt, json, os, random, sys, urllib.request
HERE = os.path.dirname(os.path.abspath(__file__)); sys.path.insert(0, HERE)
import make_card as mc
from make_card import unb, inter, W, CX, WHITE, MUTED, LIME, PANEL, LINE, DIM
from brand import header, TYPES
UP, DN, ORANGE, GREY = (38, 166, 154), (239, 83, 80), (255, 138, 61), (200, 200, 200)
NAMES = {'BTCUSD': 'Bitcoin', 'XAUUSD': 'Gold', 'EURUSD': 'EUR/USD', 'USDCAD': 'USD/CAD', 'GBPUSD': 'GBP/USD', 'USDJPY': 'USD/JPY'}
def get(n):
    with urllib.request.urlopen(f'https://wendlingfx.com/data/{n}?t={random.random()}', timeout=30) as r: return json.loads(r.read().decode())
def fmt(sym, p): return f'{p:,.0f}' if sym in ('XAUUSD', 'BTCUSD') else (f'{p:.3f}' if sym.endswith('JPY') else f'{p:.4f}')
# Weekly mood: the caption reads how hard the market moved last week and picks the tone (calm, strong, extreme).
# Thresholds per asset (weekly % change): below the first = calm, below the second = strong, above = extreme.
TIERS = {'XAUUSD': (1.5, 3.0), 'BTCUSD': (4.0, 10.0), 'EURUSD': (0.6, 1.5)}
CLOSER = 'Levels on the chart. A map, not a signal.'
def mood_caption(sym, pw, today):
    name = NAMES.get(sym, sym); o, c = pw[0]['o'], pw[-1]['c']
    hi, lo = max(b['h'] for b in pw), min(b['l'] for b in pw)
    chg = (c - o) / o * 100; rng = hi - lo; pos = (c - lo) / rng if rng else 0.5
    a, b = TIERS.get(sym, (1.0, 3.0)); mag = abs(chg); up = chg >= 0
    pct = f'{mag:.1f}%'.replace('.0%', '%'); H, Lw = fmt(sym, hi), fmt(sym, lo)
    rnd = random.Random(f'{sym}{today.isoformat()}')
    if mag >= b and not up and pos <= 0.2:
        body = rnd.choice([
            (f'{name} lost {pct} in one week. From {H} to {Lw}.', 'This is what capitulation looks like: forced selling, liquidations, everyone asking if it is over.', 'Panic sellers or patient buyers: who wins this week? 👇'),
            (f'{name} -{pct} in five days. {H} to {Lw}, almost without a pause.', 'Fear is in control. Weak hands are out, and the market is looking for whoever is still standing.', 'Is this the bottom, or just the first floor? 👇')])
    elif mag >= b and up and pos >= 0.8:
        body = rnd.choice([
            (f'{name} ran {pct} in one week and closed near the top, at {fmt(sym, c)}.', 'Greed is back. This is when people chase, and when the market likes to test them.', 'Still room to run, or late to the party? 👇'),
            (f'{name} +{pct}. Last week ended almost at the high, {H}.', 'Nobody wanted to be left out. FOMO is loud right now.', 'Breakout or trap? 👇')])
    elif mag >= b:
        body = rnd.choice([
            (f'{name} moved {pct} last week, inside a {fmt(sym, lo)} to {H} range.', 'Big swings both ways. Stops got hit on both sides.', 'Which side breaks first this week? 👇'),
            (f'Wild week for {name}: {"+" if up else "-"}{pct}, from {Lw} to {H}.', 'When the market moves like this, emotions trade more than plans.', 'Did you stick to your plan? 👇')])
    elif mag >= a:
        body = rnd.choice([
            (f'{name} {"added" if up else "dropped"} {pct} last week.', f'{"Buyers" if up else "Sellers"} were in charge. Last week high {H}, low {Lw}.', f'{"Next stop above " + H if up else "Below " + Lw + " next"}, or was that the move? 👇'),
            (f'{name}: {"+" if up else "-"}{pct} on the week, range {Lw} to {H}.', 'A clear move, not a quiet one. The question is follow-through.', 'Continuation or pullback this week? 👇')])
    else:
        body = rnd.choice([
            (f'{name} barely moved last week: {"+" if up else "-"}{pct}, stuck between {Lw} and {H}.', 'Quiet weeks are when the market loads the next move.', 'Which side do you think breaks first? 👇'),
            (f'Calm week for {name}. Range {Lw} to {H}.', 'No drama, no rush. Tight ranges rarely stay tight for long.', 'Up or down out of this box? 👇')])
    return '\n\n'.join(body + (CLOSER,))
def chart(sym, daily, h1, out):
    c4 = {}
    for t, o, h, l, c in h1:
        k = (t // 240) * 240
        if k not in c4: c4[k] = [k, o, h, l, c]
        else: x = c4[k]; x[2] = max(x[2], h); x[3] = min(x[3], l); x[4] = c
    c4 = [c4[k] for k in sorted(c4)][-60:]
    today = dt.datetime.now(dt.timezone.utc).date(); mon = today - dt.timedelta(days=today.weekday())
    days = [(dt.date.fromisoformat(b['d']), b) for b in daily]
    pd = [b for d, b in days if d < today][-1]
    pw = [b for d, b in days if mon - dt.timedelta(days=7) <= d < mon]
    L = [(max(b['h'] for b in pw), 'PWH', ORANGE), (min(b['l'] for b in pw), 'PWL', ORANGE), (pd['h'], 'PDH', GREY), (pd['l'], 'PDL', GREY)]
    t_open = (int(dt.datetime(mon.year, mon.month, mon.day, tzinfo=dt.timezone.utc).timestamp()) - 7200) // 60
    wo = [{'o': b[1]} for b in h1 if b[0] >= t_open][:1]
    if wo: L.append((wo[0]['o'], 'Open', LIME))
    TYPES['levels'] = ('MARKET', 'LEVELS  /  ' + NAMES.get(sym, sym).upper(), ORANGE)
    img, d = mc.canvas(); header(d, 'levels')
    title = NAMES.get(sym, sym) + ': levels on the chart'
    mc.tc(d, 330, title, mc.fit(d, title, 60, 820), WHITE); mc.tc(d, 410, '4-hour candles, last two weeks', inter(36, 'Medium'), MUTED)
    X0, X1, Y0, Y1 = 70, 840, 500, 1460
    d.rounded_rectangle([X0 - 20, Y0 - 20, X1 + 190, Y1 + 20], radius=20, fill=PANEL, outline=LINE, width=2)
    hi = max(max(b[2] for b in c4), max(p for p, _, _ in L)); lo = min(min(b[3] for b in c4), min(p for p, _, _ in L)); pad = (hi - lo) * 0.04; hi += pad; lo -= pad
    Y = lambda p: Y1 - (Y1 - Y0) * (p - lo) / (hi - lo)
    cw = (X1 - X0) / len(c4)
    for i, (t, o, h, l, c) in enumerate(c4):
        x = X0 + cw * i + cw / 2; col = UP if c >= o else DN
        d.line([(x, Y(h)), (x, Y(l))], fill=col, width=2)
        y1, y2 = sorted([Y(o), Y(c)]); d.rectangle([x - cw * 0.32, y1, x + cw * 0.32, max(y2, y1 + 2)], fill=col)
    items = sorted([(Y(p), p, nm, col) for p, nm, col in L]); ly = []
    for y, *_ in items: ly.append(max(y, ly[-1] + 50) if ly else y)
    for (y, p, nm, col), yy in zip(items, ly):
        x = X0
        while x < X1: d.line([(x, y), (min(x + 14, X1), y)], fill=col, width=3); x += 24
        if abs(yy - y) > 2: d.line([(X1, y), (X1 + 10, yy)], fill=col, width=2)
        d.rounded_rectangle([X1 + 10, yy - 22, X1 + 180, yy + 22], radius=8, fill=col)
        d.text((X1 + 20, yy - 16), f'{nm} {fmt(sym, p)}', font=inter(26 if sym == 'XAUUSD' else 22, 'SemiBold'), fill=(10, 10, 10))
    ty = 1510
    for k, v in [('PWH / PWL', 'last week high and low'), ('PDH / PDL', 'yesterday high and low'), ('Open', 'this week open')]:
        d.text((90, ty), k, font=inter(34, 'SemiBold'), fill=WHITE); d.text((380, ty), v, font=inter(34, 'Regular'), fill=MUTED); ty += 52
    f = unb(72); w1 = d.textlength('w', font=f); w2 = d.textlength('fx', font=f); xx = CX - (w1 + w2) / 2
    d.text((xx, 1668), 'w', font=f, fill=WHITE); d.text((xx + w1, 1668), 'fx', font=f, fill=LIME)
    mc.tc(d, 1765, 'wendlingfx.com', inter(32, 'Medium'), MUTED)
    mc.tc(d, 1815, 'Levels on the chart, not trade signals.', inter(28, 'Regular'), DIM)
    name = f'wendlingfx-levels-{sym.lower()}-{today.isoformat()}.png'; img.save(os.path.join(out, name), optimize=True)
    cap = mood_caption(sym, pw, today)
    return name, cap
def main():
    out = sys.argv[1]; syms = sys.argv[2:] or ['XAUUSD', 'EURUSD', 'BTCUSD']; os.makedirs(out, exist_ok=True)
    daily = get('market.json')['daily']; h1 = get('market-h1.json')['h1']
    for s in syms:
        if s not in daily or s not in h1: print(json.dumps({'sym': s, 'skipped': 'no data'})); continue
        name, cap = chart(s, daily[s], h1[s], out); print(json.dumps({'sym': s, 'file': name, 'caption': cap}))
if __name__ == '__main__':
    main()
