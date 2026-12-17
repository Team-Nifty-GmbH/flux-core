<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    /**
     * is_paid was never written from the repayments. Installments without an accepted
     * repayment keep their flag: a hand set is_paid is all there is to go on for them.
     */
    public function up(): void
    {
        $greatest = DB::getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';

        DB::statement(<<<SQL
            UPDATE loan_installments
            SET is_paid = (
                SELECT {$greatest}(-SUM(amount), 0)
                FROM loan_installment_transaction
                WHERE loan_installment_transaction.loan_installment_id = loan_installments.id
                  AND loan_installment_transaction.is_accepted = 1
            ) >= ROUND(principal_amount + interest_amount, 2)
            WHERE deleted_at IS NULL
              AND EXISTS (
                  SELECT 1
                  FROM loan_installment_transaction
                  WHERE loan_installment_transaction.loan_installment_id = loan_installments.id
                    AND loan_installment_transaction.is_accepted = 1
              )
        SQL);

        DB::statement(<<<SQL
            UPDATE loans
            SET remaining = ROUND((
                SELECT COALESCE(SUM({$greatest}(
                    loan_installments.principal_amount - {$greatest}(
                        COALESCE(coverage.amount, 0) - loan_installments.interest_amount,
                        0
                    ),
                    0
                )), 0)
                FROM loan_installments
                LEFT JOIN (
                    SELECT loan_installment_id, {$greatest}(-SUM(amount), 0) AS amount
                    FROM loan_installment_transaction
                    WHERE is_accepted = 1
                    GROUP BY loan_installment_id
                ) AS coverage ON coverage.loan_installment_id = loan_installments.id
                WHERE loan_installments.loan_id = loans.id
                  AND loan_installments.is_paid = 0
                  AND loan_installments.deleted_at IS NULL
                  AND COALESCE(coverage.amount, 0)
                      < ROUND(loan_installments.principal_amount + loan_installments.interest_amount, 2)
            ), 2)
        SQL);

        DB::statement(<<<'SQL'
            UPDATE loans
            SET progress = (amount - COALESCE(remaining, 0)) / amount
            WHERE amount > 0
        SQL);
    }

    public function down(): void {}
};
