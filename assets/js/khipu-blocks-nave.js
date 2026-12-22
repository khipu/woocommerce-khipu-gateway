(function() {
    const registry = window.wc && window.wc.wcBlocksRegistry;
    const settingsApi = window.wc && window.wc.wcSettings;
    if ( ! registry || ! settingsApi ) return;

    const settings = settingsApi.getSetting( 'khipunave_data', {} );
    const el = wp.element.createElement;

    // El ícono va a la derecha del nombre; el tamaño y el quiebre de línea los fija la hoja de estilos del plugin.
    const Label = () => el( 'span', { className: 'khipu-method-label', style: { display: 'inline-flex', alignItems: 'center' } },
        el( 'span', null, settings.title || 'Khipu' ),
        settings.icon ? el( 'img', { className: 'khipu-method-icon', src: settings.icon, alt: '', style: { height: '36px', width: 'auto', marginLeft: '8px' } } ) : null
    );
    const Content = () => el( 'div', null, settings.description || '' );

    registry.registerPaymentMethod( {
        name: 'khipunave',
        label: el( Label ),
        content: el( Content ),
        edit: el( Content ),
        canMakePayment: () => true,
        ariaLabel: settings.title || 'Pago con QR', 
        supports: { features: settings.supports || [ 'products' ] },
    } );    
})();
