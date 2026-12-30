# ADR 0086: Repeating amounts, bank accounts and bank files in staff pay

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

Staff pay (ADR 0080) works out and approves a month, but three things were still done by hand. A transport allowance was typed again every month, account numbers were kept on paper, and an accountant copied each transfer into the bank's form one by one.

## Decision

- **Allowances and deductions can repeat every month** (`RepeatingAmount`), each on its own payslip line with its name, until stopped or until a last month.
  - A change starts in a chosen month and earlier months keep the old amount. One month can be left out. Approved months never change.
  - Each allowance says how much of it is **untaxed**: none, all or an amount. Pension doesn't count allowances. Someone here for part of a month gets that part of an allowance, and of its untaxed part; a deduction is taken whole.
- **Staff enter the account they are paid to, and an owner confirms it** (`PayAccount`). Until then the old one stays in use, so nobody can send someone else's pay elsewhere alone. One an owner enters counts at once.
  - The person is told when anyone else enters, confirms, refuses or removes their account, which is how a change they didn't ask for is noticed. Messages and the money log have at most the last 4 digits.
  - Numbers are stored encrypted. The person, owners, and accountants who see their pay can see them; managers and support visits can't.
- **A bank file is a month's approved, unpaid pay through one bank** (`BankFile`), one for each bank, with each account as it was when the file was made.
  - **The system sends no money.** A person uploads the file or copies it into the bank's form.
  - **Nobody is paid twice:** pay in an open file can't go in another, be marked paid on its own or be sent back. The database allows one file at a time for a month's pay.
  - **Mark file paid** marks everyone paid by bank transfer, with one date and transaction number, through `MonthPay::markPaid()`, so the expense, the log and the messages are the same as for one person. Whoever's transfer failed is unticked and can go in the next file. **Cancel file** lets everyone go.
  - The numbers in a file are forgotten once it is paid or cancelled. Files are written when downloaded, never kept on disk, and each download is in the money log.
- **Excel first, CSV beside it.** Excel shortens long numbers and drops leading zeros when it opens a CSV, which spoils account numbers. The Excel file has them as text. It is written with `openspout`, which Filament already installs, now in `composer.json` as ours.
- **One general layout for every bank,** as no gym has given us its bank's own.

## Consequences

- **No legal limit on untaxed allowances is written in.** An accountant decides how much is untaxed.
- **A bank that wants its own layout** needs the columns copied into it, until we have one to follow.
- **A transfer that bounces after the file is marked paid:** the owner undoes that person's payment, and they can go in another file.
- **A gym that stops having Staff pay** can still finish the files it has open.
- **An accountant of some branches** makes files only of the people whose pay they see, and sees only such files.
- **A closed gym's accounts are erased,** with the names and last digits in its files and the names of its repeating amounts.
- **Left out:** sending transfers through a bank or Chapa, wallets such as telebirr, more than one account a person, tax numbers, and amounts worked out as a percentage of the salary. Repeating amounts and bank files aren't in the staff API.
