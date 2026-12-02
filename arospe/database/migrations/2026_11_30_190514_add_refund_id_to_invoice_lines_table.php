<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Adds `invoice_lines.refund_id` (story 0107): the refund row a corrective's
     * line settles. Nullable (every other line, and the lines of voiding correctives, have none),
     * restrict on delete and a plain, non-unique index: one refund row can be settled on two invoices.
     */
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->foreignUuid('refund_id')->nullable()->after('order_item_id')->constrained('refunds')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations: the foreign key goes before the column.
     */
    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table): void {
            $table->dropForeign(['refund_id']);
            $table->dropColumn('refund_id');
        });
    }
};
