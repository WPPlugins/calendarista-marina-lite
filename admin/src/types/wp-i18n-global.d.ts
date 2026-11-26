/** wp-i18n, enqueued as a dependency of the admin bundle. */
declare const wp: {
  i18n: {
    __: (text: string, domain?: string) => string;
    _n: (single: string, plural: string, number: number, domain?: string) => string;
    _x: (text: string, context: string, domain?: string) => string;
    _nx: (single: string, plural: string, number: number, context: string, domain?: string) => string;
  };
};
