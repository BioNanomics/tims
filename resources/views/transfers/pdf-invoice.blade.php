<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transfer Invoice #{{ $transfer->id }}</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 12px;
            color: #333;
            line-height: 1.4;
        }
        .header {
            text-align: center;
            margin-bottom: 15px;
            padding-bottom: 10px;
            border-bottom: 3px solid #4B5563;
        }
        .header h1 {
            margin: 0;
            font-size: 28px;
            color: #1F2937;
        }
        .header .transfer-id {
            font-size: 14px;
            color: #6B7280;
            margin-top: 5px;
        }
        .info-section {
            margin-bottom: 15px;
        }
        .info-grid {
            display: table;
            width: 100%;
            margin-bottom: 10px;
        }
        .info-row {
            display: table-row;
        }
        .info-label {
            display: table-cell;
            font-weight: bold;
            padding: 4px 10px 4px 0;
            width: 35%;
            color: #4B5563;
        }
        .info-value {
            display: table-cell;
            padding: 4px 0;
            color: #1F2937;
        }
        .section-title {
            font-size: 16px;
            font-weight: bold;
            color: #1F2937;
            margin: 15px 0 8px 0;
            padding-bottom: 6px;
            border-bottom: 2px solid #E5E7EB;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .items-table th {
            background-color: #F3F4F6;
            padding: 6px 6px;
            text-align: left;
            font-weight: bold;
            color: #374151;
            border-bottom: 2px solid #D1D5DB;
        }
        .items-table td {
            padding: 5px 6px;
            border-bottom: 1px solid #E5E7EB;
        }
        .items-table tr:last-child td {
            border-bottom: none;
        }
        .text-right {
            text-align: right;
        }
        .text-center {
            text-align: center;
        }
        .summary-box {
            background-color: #F9FAFB;
            padding: 10px;
            border-radius: 8px;
            margin-top: 10px;
        }
        .summary-row {
            display: table;
            width: 100%;
            margin-bottom: 5px;
        }
        .summary-label {
            display: table-cell;
            font-weight: bold;
            color: #4B5563;
            width: 70%;
        }
        .summary-value {
            display: table-cell;
            text-align: right;
            color: #1F2937;
            font-weight: bold;
        }
        .total-row {
            border-top: 2px solid #D1D5DB;
            padding-top: 8px;
            margin-top: 8px;
        }
        .total-row .summary-label,
        .total-row .summary-value {
            font-size: 16px;
            color: #1F2937;
        }
        .footer {
            margin-top: 20px;
            padding-top: 10px;
            border-top: 1px solid #E5E7EB;
            text-align: center;
            font-size: 9px;
            color: #6B7280;
            line-height: 1.3;
        }
        .badge {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 10px;
            font-size: 10px;
            font-weight: bold;
        }
        .badge-permanent {
            background-color: #DBEAFE;
            color: #1E40AF;
        }
        .badge-loan {
            background-color: #FEF3C7;
            color: #92400E;
        }
        .price-override-notice {
            background-color: #FEF3C7;
            border-left: 4px solid #F59E0B;
            padding: 10px 12px;
            margin: 10px 0;
            border-radius: 6px;
        }
        .price-override-notice .notice-title {
            font-weight: bold;
            color: #92400E;
            font-size: 12px;
            margin-bottom: 6px;
            display: block;
        }
        .price-override-notice .notice-content {
            font-size: 11px;
            color: #78350F;
            line-height: 1.5;
        }
        .price-override-notice .price-comparison {
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px solid #FDE68A;
        }
        .price-override-notice .price-row {
            display: table;
            width: 100%;
            margin-bottom: 3px;
        }
        .price-override-notice .price-label {
            display: table-cell;
            width: 60%;
            color: #78350F;
        }
        .price-override-notice .price-amount {
            display: table-cell;
            text-align: right;
            font-weight: bold;
            color: #92400E;
        }
        .price-override-notice .price-difference {
            font-weight: bold;
            padding: 4px 8px;
            background-color: #FBBF24;
            color: #78350F;
            border-radius: 4px;
            display: inline-block;
            margin-top: 4px;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>Transfer Summary</h1>
        <div class="transfer-id">Transfer #{{ $transfer->id }}</div>
    </div>

    <div class="info-section">
        <div class="info-grid">
            <div class="info-row">
                <div class="info-label">Date Completed:</div>
                <div class="info-value">{{ $transfer->completed_at ? $transfer->completed_at->setTimezone(config('app.timezone'))->format('M j, Y g:i A T') : 'N/A' }}</div>
            </div>
            <div class="info-row">
                <div class="info-label">From → To:</div>
                <div class="info-value">{{ $transfer->sourceLocation->name ?? 'N/A' }} → {{ $transfer->destinationLocation->name ?? 'N/A' }}</div>
            </div>
            <div class="info-row">
                <div class="info-label">Transfer Type:</div>
                <div class="info-value">{{ $transfer->is_trusted_transfer ? 'Trusted Transfer' : 'Ad-Hoc Transfer' }} • {{ ucfirst($transfer->status) }}</div>
            </div>
        </div>
    </div>

    <div class="section-title">Transferred Items</div>

    <table class="items-table">
        <thead>
            <tr>
                <th>Item Name</th>
                <th class="text-center">Quantity</th>
                <th class="text-center">Type</th>
                <th class="text-right">Unit Price</th>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transfer->transferItems as $item)
            <tr>
                <td>
                    {{ $item->sourceItem->name ?? $item->source_item_name ?? 'N/A' }}@if($item->sourceItem && $item->sourceItem->sku) <span style="color: #6B7280; font-size: 10px;">({{ $item->sourceItem->sku }})</span>@endif
                </td>
                <td class="text-center">{{ $item->quantity_approved ?? $item->quantity }}</td>
                <td class="text-center">
                    <span class="badge badge-{{ $item->transfer_type }}">{{ ucfirst($item->transfer_type) }}</span>@if($item->transfer_type === 'loan' && $item->expected_return_at) <span style="color: #6B7280; font-size: 10px;">Return: {{ \Carbon\Carbon::parse($item->expected_return_at)->format('M j, Y') }}</span>@endif
                </td>
                {{-- Same unit price as the Total Value: the price recorded for the charge, else the current price --}}
                <td class="text-right">
                    @if($item->transfer_type === 'permanent' && $item->chargeableUnitPrice() > 0)
                        ${{ \App\Support\UnitPrice::format($item->chargeableUnitPrice(), ',') }}
                    @else
                        <span style="color: #9CA3AF;">N/A</span>
                    @endif
                </td>
                <td class="text-right">
                    @if($item->transfer_type === 'permanent' && $item->chargeableUnitPrice() > 0)
                        ${{ number_format($item->chargeableValue(), 2) }}
                    @else
                        <span style="color: #9CA3AF;">N/A</span>
                    @endif
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <div class="summary-box">
        <div class="summary-row">
            <div class="summary-label">Total Transfer Value:</div>
            <div class="summary-value">${{ number_format($transferValue, 2) }}</div>
        </div>

        @if($transfer->is_trusted_transfer && $transfer->charge_applied)
        <div class="summary-row">
            <div class="summary-label">Charge Applied:@if($transfer->price_overridden) <span style="color: #F59E0B; font-size: 10px; font-weight: bold;">⚠ Override</span>@endif</div>
            <div class="summary-value">
                @if($transfer->price_overridden && $transfer->override_charge_amount !== null)
                    ${{ number_format($transfer->override_charge_amount, 2) }}
                @elseif($transfer->charge_amount !== null)
                    ${{ number_format($transfer->charge_amount, 2) }}
                @else
                    ${{ number_format($transferValue, 2) }}
                @endif
            </div>
        </div>

        <div class="summary-row total-row">
            <div class="summary-label">Final Amount:</div>
            <div class="summary-value">
                @if($transfer->price_overridden && $transfer->override_charge_amount !== null)
                    ${{ number_format($transfer->override_charge_amount, 2) }}
                @elseif($transfer->charge_amount !== null)
                    ${{ number_format($transfer->charge_amount, 2) }}
                @else
                    ${{ number_format($transferValue, 2) }}
                @endif
            </div>
        </div>
        @else
        <div class="summary-row">
            <div class="summary-label">Charge Applied:</div>
            <div class="summary-value">$0.00</div>
        </div>

        <div class="summary-row total-row">
            <div class="summary-label">Final Amount:</div>
            <div class="summary-value">$0.00</div>
        </div>
        @endif
    </div>

    @if($transfer->price_overridden && $transfer->calculated_charge_amount !== null && $transfer->override_charge_amount !== null)
    <div class="price-override-notice">
        <span class="notice-title">⚠ Price Override Applied</span>
        <div class="notice-content">
            The sender modified the original calculated price for this transfer. The final charge reflects the sender's adjustment, which was approved by the receiver.

            <div class="price-comparison">
                <div class="price-row">
                    <div class="price-label">Original Calculated Amount:</div>
                    <div class="price-amount">${{ number_format($transfer->calculated_charge_amount, 2) }}</div>
                </div>
                <div class="price-row">
                    <div class="price-label">Sender Override Amount:</div>
                    <div class="price-amount">${{ number_format($transfer->override_charge_amount, 2) }}</div>
                </div>
                <div class="price-row">
                    <div class="price-label">
                        @php
                            $difference = $transfer->override_charge_amount - $transfer->calculated_charge_amount;
                            $isIncrease = $difference > 0;
                        @endphp
                        Price Adjustment:
                    </div>
                    <div class="price-amount">
                        <span class="price-difference">
                            {{ $isIncrease ? '+' : '' }}${{ number_format(abs($difference), 2) }}
                            ({{ $isIncrease ? 'increase' : 'decrease' }})
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif

    @if($transfer->notes)
    <div class="section-title">Notes</div>
    <div style="padding: 8px; background-color: #F9FAFB; border-radius: 6px; margin-bottom: 10px; font-size: 11px;">
        {{ $transfer->notes }}
    </div>
    @endif

    <div class="footer">
        <p style="margin: 0 0 3px 0;">Generated on {{ now()->setTimezone(config('app.timezone'))->format('M j, Y g:i A T') }} by {{ $exportedBy }}</p>
        <p style="margin: 0;">This is a system-generated document for Transfer #{{ $transfer->id }}</p>
    </div>
</body>
</html>

