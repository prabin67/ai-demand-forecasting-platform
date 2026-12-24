#!/usr/bin/env python3
"""Prepare the UCI "Online Retail II" file for the ForeSight importers.

Input : online_retail_II.xlsx from https://archive.ics.uci.edu/dataset/502/online+retail+ii
        (CC BY 4.0, credit the dataset wherever its results are used)
Output: two CSV files in --out
          online_retail_products.csv   sku,name,unit_cost
          online_retail_sales.csv      sku,date,quantity,reference   (same layout as demo-sales.csv)

What it does, in order (every step prints how many rows it removed, so the
numbers can go in the report):
  1. read every sheet; where two sheets cover the same days keep one copy
  2. keep product rows only (5-digit stock codes, an optional trailing letter or two)
     and drop rows with a price of zero or less
  3. cut the history to whole Monday-to-Sunday weeks
  4. add up the quantity per product and day; cancellations are negative
     quantities and are netted against that day's sales
  5. keep the products that sold in most weeks (the ones a forecast is meant for)

Not done on purpose: no outlier removal, no filling of gaps (the app zero-fills
weeks without sales itself).

Usage:
  pip install pandas openpyxl          (do not add these to requirements.txt)
  python tools/prepare_online_retail.py D:\\datasets\\online_retail_II.xlsx --out D:\\datasets\\prepared
"""

import argparse
import re
import sys
from pathlib import Path

import pandas as pd

PRODUCT_CODE = re.compile(r"^\d{5}[A-Z]{0,2}$")

# The file and its documentation spell some headings differently.
HEADINGS = {
    "invoice": "invoice",
    "invoiceno": "invoice",
    "stockcode": "sku",
    "description": "name",
    "quantity": "quantity",
    "invoicedate": "date",
    "price": "price",
    "unitprice": "price",
}


def load(path: Path) -> pd.DataFrame:
    """Read every sheet. Where a later sheet starts inside an earlier one, the later copy wins."""
    sheets = pd.read_excel(path, sheet_name=None)
    frames = []

    for name, frame in sheets.items():
        frame = frame.rename(columns=lambda c: HEADINGS.get(re.sub(r"[^a-z]", "", str(c).lower()), None) or c)
        missing = {"sku", "quantity", "date", "price"} - set(frame.columns)

        if missing:
            sys.exit(f"Sheet '{name}' has no column for: {', '.join(sorted(missing))}. Found: {list(frame.columns)}")

        frame = frame[[c for c in ("invoice", "sku", "name", "quantity", "date", "price") if c in frame.columns]].copy()
        frame["date"] = pd.to_datetime(frame["date"], errors="coerce")
        frames.append(frame.dropna(subset=["date"]))
        print(f"  sheet '{name}': {len(frame):,} rows, {frames[-1]['date'].min():%Y-%m-%d} to {frames[-1]['date'].max():%Y-%m-%d}")

    kept = []

    for i, frame in enumerate(frames):
        later_starts = [later["date"].min() for later in frames[i + 1:]]

        if later_starts:
            frame = frame[frame["date"] < min(later_starts)]

        kept.append(frame)

    combined = pd.concat(kept, ignore_index=True)
    dropped = sum(len(f) for f in frames) - len(combined)
    print(f"  overlap between sheets removed: {dropped:,} rows")

    return combined


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("xlsx", type=Path, help="online_retail_II.xlsx")
    parser.add_argument("--out", type=Path, required=True, help="folder for the two CSV files (not inside the repository)")
    parser.add_argument("--top", type=int, default=100, help="how many products to keep (default 100)")
    parser.add_argument("--min-active-share", type=float, default=0.7, help="share of weeks a product must have net sales in (default 0.7)")
    args = parser.parse_args()

    if not args.xlsx.is_file():
        sys.exit(f"File not found: {args.xlsx}")

    args.out.mkdir(parents=True, exist_ok=True)

    print("Reading (this takes a few minutes for the full file)...")
    data = load(args.xlsx)
    print(f"Rows read: {len(data):,}")

    data["sku"] = data["sku"].astype(str).str.strip().str.upper().str.replace(r"\.0$", "", regex=True)
    data["quantity"] = pd.to_numeric(data["quantity"], errors="coerce")
    data["price"] = pd.to_numeric(data["price"], errors="coerce")
    data = data.dropna(subset=["quantity", "price"])

    before = len(data)
    data = data[data["sku"].str.match(PRODUCT_CODE)]
    print(f"Not a product code (postage, fees, samples, adjustments): {before - len(data):,} rows removed")

    before = len(data)
    data = data[data["price"] > 0]
    print(f"Price of zero or less: {before - len(data):,} rows removed")

    # Whole weeks only: the app counts the last week with sales as complete.
    first = data["date"].min().normalize()
    last = data["date"].max().normalize()
    start = first + pd.Timedelta(days=(7 - first.weekday()) % 7)
    end = last - pd.Timedelta(days=(last.weekday() + 1) % 7)
    before = len(data)
    data = data[(data["date"] >= start) & (data["date"] < end + pd.Timedelta(days=1))]
    weeks = (end - start).days // 7 + 1
    print(f"History cut to whole weeks, {start:%Y-%m-%d} (Monday) to {end:%Y-%m-%d} (Sunday), {weeks} weeks: {before - len(data):,} rows removed")

    data["day"] = data["date"].dt.normalize()
    daily = data.groupby(["sku", "day"], as_index=False)["quantity"].sum()
    daily = daily[daily["quantity"] != 0]

    daily["week"] = daily["day"] - pd.to_timedelta(daily["day"].dt.day_of_week, unit="D")
    weekly = daily.groupby(["sku", "week"], as_index=False)["quantity"].sum()
    active = weekly[weekly["quantity"] > 0].groupby("sku")["week"].nunique().rename("active_weeks")
    units = weekly[weekly["quantity"] > 0].groupby("sku")["quantity"].sum().rename("units")
    ranking = pd.concat([active, units], axis=1).fillna(0)

    needed = int(round(args.min_active_share * weeks))
    eligible = ranking[ranking["active_weeks"] >= needed]
    chosen = eligible.sort_values(["active_weeks", "units"], ascending=False).head(args.top)

    print(f"Products in the file: {len(ranking):,}. With net sales in at least {needed} of {weeks} weeks: {len(eligible):,}. Kept: {len(chosen)}")

    if chosen.empty:
        sys.exit("No product sold in enough weeks. Lower --min-active-share.")

    share = chosen["units"].sum() / ranking["units"].sum()
    zero_weeks = 1 - chosen["active_weeks"].sum() / (len(chosen) * weeks)
    print(f"Kept products make up {share:.0%} of all units sold; {zero_weeks:.0%} of their weeks have no net sales")

    keep = set(chosen.index)
    sales = daily[daily["sku"].isin(keep)].sort_values(["day", "sku"])
    sales_out = pd.DataFrame(
        {
            "sku": sales["sku"],
            "date": sales["day"].dt.strftime("%Y-%m-%d"),
            "quantity": sales["quantity"].round().astype(int),
            "reference": "OR-" + sales["day"].dt.strftime("%Y%m%d") + "-" + sales["sku"],
        }
    )

    rows = data[data["sku"].isin(keep)]
    names = rows.dropna(subset=["name"]).groupby("sku")["name"].agg(lambda s: s.astype(str).str.strip().mode().iloc[0])
    prices = rows.groupby("sku")["price"].median().round(2)
    products_out = pd.DataFrame({"sku": sorted(keep)})
    products_out["name"] = products_out["sku"].map(names).fillna(products_out["sku"]).str.title().str.slice(0, 250)
    products_out["unit_cost"] = products_out["sku"].map(prices)

    products_path = args.out / "online_retail_products.csv"
    sales_path = args.out / "online_retail_sales.csv"
    products_out.to_csv(products_path, index=False, encoding="utf-8")
    sales_out.to_csv(sales_path, index=False, encoding="utf-8")

    print(f"Wrote {products_path} ({len(products_out)} products)")
    print(f"Wrote {sales_path} ({len(sales_out):,} rows, {int((sales_out['quantity'] < 0).sum()):,} of them net returns)")
    print("Prices are the retailer's selling prices in pounds; the app stores them as unit cost.")


if __name__ == "__main__":
    main()