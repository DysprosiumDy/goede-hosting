<?php
/**
 * Forms: templates to start a new form from (sidebar panel "Sjabloon" in the
 * form editor). More templates: filter goede_hosting_form_templates, each
 * key => array( label, description, blocks ), blocks as array( block name, attributes ).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * One field block for a template.
 *
 * @param string $type  Field type.
 * @param string $label Label.
 * @param string $key   Technical name.
 * @param array  $extra More attributes.
 * @return array
 */
function goede_hosting_form_template_field( $type, $label, $key, $extra = array() ) {
	return array(
		'goede-hosting/veld',
		array_merge(
			array(
				'type'  => $type,
				'label' => $label,
				'key'   => $key,
			),
			$extra
		),
	);
}

/**
 * The templates.
 *
 * @return array<string, array{label: string, description: string, blocks: array}>
 */
function goede_hosting_form_templates() {
	$f         = 'goede_hosting_form_template_field';
	$consent   = $f(
		'consent',
		__( 'Toestemming', 'goede-hosting' ),
		'toestemming',
		array(
			'required'    => true,
			'placeholder' => __( 'Ik ga ermee akkoord dat mijn gegevens worden bewaard om op mijn bericht te reageren.', 'goede-hosting' ),
		)
	);
	$templates = array(
		'contact'     => array(
			'label'       => __( 'Contact', 'goede-hosting' ),
			'description' => __( 'Naam, e-mail, telefoon (optioneel) en bericht.', 'goede-hosting' ),
			'blocks'      => array(
				$f( 'text', __( 'Naam', 'goede-hosting' ), 'naam', array( 'required' => true ) ),
				$f(
					'email',
					__( 'E-mail', 'goede-hosting' ),
					'email',
					array(
						'required' => true,
						'width'    => 'half',
					)
				),
				$f( 'tel', __( 'Telefoon', 'goede-hosting' ), 'telefoon', array( 'width' => 'half' ) ),
				$f( 'textarea', __( 'Bericht', 'goede-hosting' ), 'bericht', array( 'required' => true ) ),
				$consent,
			),
		),
		'offerte'     => array(
			'label'       => __( 'Offerte aanvragen', 'goede-hosting' ),
			'description' => __( 'Twee stappen: contactgegevens, daarna de aanvraag met een bijlage.', 'goede-hosting' ),
			'blocks'      => array(
				array( 'core/paragraph', array( 'content' => __( 'Vertel ons wat je zoekt, dan sturen we je een vrijblijvende offerte.', 'goede-hosting' ) ) ),
				$f(
					'text',
					__( 'Naam', 'goede-hosting' ),
					'naam',
					array(
						'required' => true,
						'width'    => 'half',
					)
				),
				$f( 'text', __( 'Bedrijf', 'goede-hosting' ), 'bedrijf', array( 'width' => 'half' ) ),
				$f(
					'email',
					__( 'E-mail', 'goede-hosting' ),
					'email',
					array(
						'required' => true,
						'width'    => 'half',
					)
				),
				$f( 'tel', __( 'Telefoon', 'goede-hosting' ), 'telefoon', array( 'width' => 'half' ) ),
				array( 'goede-hosting/stap', array( 'label' => __( 'Je aanvraag', 'goede-hosting' ) ) ),
				$f(
					'radio',
					__( 'Waar gaat het om?', 'goede-hosting' ),
					'onderwerp',
					array(
						'required' => true,
						'options'  => __( "Nieuwe website\nWebsite vernieuwen\nIets anders", 'goede-hosting' ),
						'summary'  => true,
					)
				),
				$f(
					'url',
					__( 'Huidige website', 'goede-hosting' ),
					'huidige_website',
					array(
						'placeholder' => 'https://',
						'logic'       => array(
							'action' => 'show',
							'match'  => 'all',
							'rules'  => array(
								array(
									'field' => 'onderwerp',
									'op'    => 'is',
									'value' => __( 'Website vernieuwen', 'goede-hosting' ),
								),
							),
						),
					)
				),
				$f( 'select', __( 'Budget', 'goede-hosting' ), 'budget', array( 'options' => __( "Weet ik nog niet\nTot € 1.000\n€ 1.000 – € 2.500\nMeer dan € 2.500", 'goede-hosting' ) ) ),
				$f( 'date', __( 'Gewenste startdatum', 'goede-hosting' ), 'startdatum', array( 'width' => 'half' ) ),
				$f(
					'file',
					__( 'Bijlage (optioneel)', 'goede-hosting' ),
					'bijlage',
					array(
						'accept'  => 'pdf, jpg, png, docx',
						'maxSize' => 5,
					)
				),
				$f( 'textarea', __( 'Toelichting', 'goede-hosting' ), 'toelichting', array( 'required' => true ) ),
				$consent,
			),
		),
		'terugbellen' => array(
			'label'       => __( 'Terugbelverzoek', 'goede-hosting' ),
			'description' => __( 'Naam, telefoon en het beste moment om te bellen.', 'goede-hosting' ),
			'blocks'      => array(
				$f( 'text', __( 'Naam', 'goede-hosting' ), 'naam', array( 'required' => true ) ),
				$f(
					'tel',
					__( 'Telefoonnummer', 'goede-hosting' ),
					'telefoon',
					array(
						'required' => true,
						'summary'  => true,
					)
				),
				$f( 'radio', __( 'Wanneer kunnen we je het beste bellen?', 'goede-hosting' ), 'moment', array( 'options' => __( "'s Ochtends\n's Middags\nMaakt niet uit", 'goede-hosting' ) ) ),
				$f( 'textarea', __( 'Waar gaat het over?', 'goede-hosting' ), 'onderwerp' ),
				$consent,
			),
		),
		'afspraak'    => array(
			'label'       => __( 'Afspraak maken', 'goede-hosting' ),
			'description' => __( 'Voorkeursdatum, dagdeel en contactgegevens.', 'goede-hosting' ),
			'blocks'      => array(
				$f( 'text', __( 'Naam', 'goede-hosting' ), 'naam', array( 'required' => true ) ),
				$f(
					'email',
					__( 'E-mail', 'goede-hosting' ),
					'email',
					array(
						'required' => true,
						'width'    => 'half',
					)
				),
				$f( 'tel', __( 'Telefoon', 'goede-hosting' ), 'telefoon', array( 'width' => 'half' ) ),
				$f(
					'date',
					__( 'Voorkeursdatum', 'goede-hosting' ),
					'datum',
					array(
						'required' => true,
						'width'    => 'half',
						'summary'  => true,
					)
				),
				$f(
					'select',
					__( 'Dagdeel', 'goede-hosting' ),
					'dagdeel',
					array(
						'options' => __( "Ochtend\nMiddag\nAvond", 'goede-hosting' ),
						'width'   => 'half',
					)
				),
				$f( 'textarea', __( 'Opmerkingen', 'goede-hosting' ), 'opmerkingen' ),
				$consent,
			),
		),
	);
	return (array) apply_filters( 'goede_hosting_form_templates', $templates );
}
