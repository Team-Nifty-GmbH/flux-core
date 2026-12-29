# Payment reminder run

The payment reminder run in accounting lists invoices whose next reminder is due, grouped by customer and reminder level. Invoices without an email address on the order or contact are not listed. Direct debit invoices only appear after a debit has failed.

## Select and send reminders

When more than 50 groups are due, they are split into pages. The line above the list shows the number and total of all due invoices that match the filters, including those on other pages.

All invoices on a page are selected at first. "Send selected" only sends the selected invoices of the page shown. The next due invoices then move up. "Send" on a group sends the selected invoices of that group. When none of them is selected, it sends all invoices of the group.

When the reminder text or the email template of a reminder level is missing, the affected invoices stay in the list and the reason is shown.

A deselected invoice stays deselected and a changed recipient stays changed when you change the page, filter or send. Both last until you reload or leave the page.

When an invoice was reminded or postponed in the meantime, for example in another window, nothing is sent for it. A notice is shown and the list is reloaded.
