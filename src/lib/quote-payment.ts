export interface QuotePaymentFields {
  nakamaQuotePaymentEligible?: unknown;
  databaseId?: number;
  orderKey?: string;
}

interface QuotePaymentEligibilityNode {
  id?: unknown;
  nakamaQuotePaymentEligible?: unknown;
  nakamaQuoteCheckoutPaymentUrl?: unknown;
}

interface QuotePaymentActions {
  nakamaQuotePaymentEligible: boolean;
  nakamaQuoteCheckoutPaymentUrl?: string;
}

export function mergeQuotePaymentEligibility<T extends { id: string }>(
  orders: readonly T[],
  nodes: unknown,
): Array<T & QuotePaymentActions> {
  const actionsById = new Map<string, QuotePaymentActions>();

  if (Array.isArray(nodes)) {
    for (const rawNode of nodes) {
      const node = rawNode as QuotePaymentEligibilityNode;
      if (typeof node?.id === 'string') {
        actionsById.set(node.id, {
          nakamaQuotePaymentEligible: node.nakamaQuotePaymentEligible === true,
          nakamaQuoteCheckoutPaymentUrl: typeof node.nakamaQuoteCheckoutPaymentUrl === 'string'
            ? node.nakamaQuoteCheckoutPaymentUrl
            : undefined,
        });
      }
    }
  }

  return orders.map(order => {
    const actions = actionsById.get(order.id);
    return {
      ...order,
      nakamaQuotePaymentEligible: actions?.nakamaQuotePaymentEligible === true,
      nakamaQuoteCheckoutPaymentUrl: actions?.nakamaQuoteCheckoutPaymentUrl,
    };
  });
}

export function canShowQuotePaymentActions(order: QuotePaymentFields): boolean {
  return order.nakamaQuotePaymentEligible === true
    && Number.isInteger(order.databaseId)
    && Number(order.databaseId) > 0
    && typeof order.orderKey === 'string'
    && order.orderKey.length > 0;
}
