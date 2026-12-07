/** Figures from App\Petrol\AttendantCash, shared by the cash desk, My cash and the shift page. */
export type BagLine = {
    currency: string;
    cashSoldMinor: number;
    handedInMinor: number;
    countedAtCloseMinor: number;
    pendingMinor: number;
    heldMinor: number;
    toHandInMinor: number;
    shortMinor: number;
    limitMinor: number;
    overLimit: boolean;
    handIns: number;
};

export type AttendantCashRow = {
    attendantId: string;
    name: string;
    onPump: boolean;
    sales: number;
    litres: string;
    payments: { kind: string; currency: string; minor: number }[];
    currencies: BagLine[];
    overLimit: boolean;
    holding: boolean;
};

export type HandIn = {
    id: string;
    number: string | null;
    attendant: string;
    attendantId: string;
    cashier: string | null;
    cashierId: string | null;
    currency: string;
    declaredMinor: number;
    countedMinor: number | null;
    status: string;
    note: string | null;
    at: string | null;
    countedAt: string | null;
    recordedByCashier?: boolean;
    acknowledged?: boolean;
};

export const PAYMENT_KINDS: Record<string, string> = {
    cash: 'Cash',
    mobile_money: 'Mobile money',
    bank: 'Bank transfer',
    credit: 'Credit',
};
