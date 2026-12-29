# Fixed Assets

**[Accounting > Fixed Assets](/accounting/fixed-assets)** manages acquisitions that are depreciated over several years. nuxbe creates the depreciation schedule, books the depreciations that are due and keeps the book value.

## Creating a fixed asset

1. Click **New**.
2. Optional: Pick the **Purchase Order** and the **Order Position**. Supplier, name, acquisition cost and acquisition date are taken over, the fixed asset account only if the position is booked on an asset account.
3. Fill in the remaining fields and click **Save**.

| Field                                          | Meaning                                                                                                          |
| ---------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| **Fixed Asset Account**                        | Account of the type asset that holds the fixed asset                                                             |
| **Depreciation Account**                       | Expense account for the monthly depreciation                                                                     |
| **Acquired At**                                | Date of the acquisition                                                                                          |
| **Depreciation Starts At**                     | If left empty, the depreciation starts in the month of acquisition. The full month always counts.                |
| **Depreciated Elsewhere Until**                | nuxbe does not book the months up to and including this one, but they reduce the book value                      |
| **Opening Book Value**                         | Optional. Book value at the end of the last month depreciated elsewhere, see [below](#taking-over-a-fixed-asset) |
| **Acquisition Cost**                           | Net amount                                                                                                       |
| **Residual Value**                             | Amount that remains at the end of the useful life                                                                |
| **Useful Life In Months**                      | 1 to 600 months                                                                                                  |
| **Round Yearly Depreciation To Whole Amounts** | Off by default, see [below](#rounding-to-whole-amounts)                                                          |

> **Note:** If the depreciation starts before the current calendar year, **Depreciated Elsewhere Until** is required. This keeps nuxbe from booking into closed years unnoticed.

## Depreciation schedule

nuxbe depreciates linearly. The monthly rate is rounded down to the cent, the remainder goes into the last month. Other rules apply if an opening book value or the yearly rounding is set, see below. The tab **Depreciation Schedule** shows every month with amount, book value and status:

- **Booked**: The depreciation is in the bookings.
- **Depreciated Elsewhere**: The month was depreciated before the asset was managed in nuxbe.
- **Due**: The month has ended but is not booked yet.
- **Open**: The month is in the future.
- **Disposed**: The month is after the disposal and is no longer booked.

## Taking over a fixed asset

If a fixed asset was depreciated in another accounting before, enter **Depreciated Elsewhere Until** and the **Opening Book Value** from there. The schedule then starts in the following month with exactly this value.

- The original monthly rate continues, rounded to the nearest cent. The last month absorbs the difference.
- If the value differs from the schedule by a monthly rate or more, for example after a special depreciation, it is spread evenly over the remaining months.
- Without an opening book value nuxbe calculates the book value from acquisition cost and useful life.

Example: 6,000.00 over 36 months is 166.67 a month. With an opening book value of 4,000.00 after 12 months nuxbe books 166.67 for 23 months and 166.59 in the last one.

## Rounding to whole amounts

Some accountings depreciate whole amounts per year. With **Round Yearly Depreciation To Whole Amounts** nuxbe does the same for this fixed asset. The depreciation rate is rounded to two decimals, the yearly amount to a whole amount. The first year also takes the cents of the acquisition cost.

> **Note:** When taking over a rounded fixed asset, use the book value at the end of a year. Within a year single months can differ from the previous accounting.

## Booking depreciations

On the first of each month nuxbe books all depreciations that are due, each on the last day of its month. **Book Until Today** does the same for a single fixed asset. nuxbe asks once before it books.

> **Note:** If one of the accounts can no longer be booked on, for example because its type was changed, the monthly run skips the fixed asset. Its months stay **Due**.

Once a depreciation is booked, amounts, useful life, depreciation start, opening book value, rounding and accounts can no longer be changed.

## Linking a purchase order

The tab **General** shows the linked **Purchase Order**. Clicking the label opens the order if you are allowed to open orders.

1. Click **Edit**.
2. Pick a purchase order of the same tenant or clear the field.
3. Click **Save**.

This also works after depreciations have been booked and after the disposal. Amounts, accounts and depreciations do not change. Changing the order removes the previously linked order position.

The order in turn lists its fixed assets in the tab **Related processes**. In the list of fixed assets you can show the order number and the invoice number through the column selection under **Order**.

## Reversing bookings

1. Click **Reverse Bookings**.
2. Pick the date from which on the depreciations are reversed.
3. Click **Reverse**.

Booked depreciations are not deleted. nuxbe adds a counter booking dated today for each of them, past months stay unchanged. The months are **Due** again afterwards and are booked again with the next run unless you change the fixed asset before. The new bookings are dated on the day of the run, not on the old end of the month, so a closed year stays unchanged as well.

## Disposing of a fixed asset

If a fixed asset is sold, scrapped or withdrawn, click **Dispose** and enter the date and the disposal account. nuxbe books the depreciation up to and including the disposal month and the remaining book value on the disposal account.

**Revert Disposal** reverses the remaining book value and the depreciation of the disposal month, if that was booked before the end of the month, with counter bookings. The depreciation schedule continues afterwards. Whatever was due up to the day of the reversal is booked with the date of the run. The same applies to a new disposal that is not dated after the reversal: it is booked on the day it is entered.
