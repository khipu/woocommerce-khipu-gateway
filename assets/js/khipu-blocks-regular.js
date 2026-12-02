(function() {
    const registry = window.wc && window.wc.wcBlocksRegistry;
    const settingsApi = window.wc && window.wc.wcSettings;
    if ( ! registry || ! settingsApi ) return;

    const settings = settingsApi.getSetting( 'khipuregulartransfer_data', {} );
    const el = wp.element.createElement;

    const Label = () => el( 'span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
        settings.icon ? el( 'img', { src: settings.icon, alt: '', style: { height: '32px', width: 'auto' } } ) : null,
        settings.title || 'Khipu'
    );
    const Content = () => el( 'div', null, settings.description || '' );

    // Rango de montos del medio (settings.amount_range, solo PEN): fuera de él la fila no se
    // ofrece. El servidor aplica la misma regla (WC_Khipu_Methods::out_of_range); esto la
    // repite en el navegador porque en Blocks el total cambia sin recargar la página.
    const inRange = ( args ) => {
        const r = settings.amount_range;
        const totals = args && args.cartTotals;
        if ( ! r || ! totals || totals.currency_code !== r.currency ) return true;
        const minor = Number( totals.currency_minor_unit );
        const total = Number( totals.total_price );
        if ( ! isFinite( minor ) || ! isFinite( total ) ) return true;
        const unit = Math.pow( 10, minor );
        if ( r.min !== null && r.min !== undefined ) {
            const min = Number( r.min ) * unit;
            if ( r.min_inclusive ? total < min : total <= min ) return false;
        }
        if ( r.max !== null && r.max !== undefined ) {
            const max = Number( r.max ) * unit;
            if ( r.max_inclusive ? total > max : total >= max ) return false;
        }
        return true;
    };

    registry.registerPaymentMethod( {
        name: 'khipuregulartransfer',
        label: el( Label ),
        content: el( Content ),
        edit: el( Content ),
        canMakePayment: inRange,
        ariaLabel: settings.title || 'Pago con Transferencia Manual', 
        supports: { features: settings.supports || [ 'products' ] },
    } );    
})();
