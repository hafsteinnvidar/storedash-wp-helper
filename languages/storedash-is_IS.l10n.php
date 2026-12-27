<?php
/**
 * Icelandic translations (WordPress 6.5+ PHP translation file).
 *
 * Covers the shopper- and merchant-facing gift card strings, the shopper-facing
 * rewards credit strings, plus selected storefront widget strings. Loaded by
 * load_plugin_textdomain() from this folder; WordPress versions before 6.5
 * ignore it and show English.
 *
 * @package StoreDash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'domain'       => 'storedash',
	'plural-forms' => 'nplurals=2; plural=(n % 10 != 1 || n % 100 == 11);',
	'language'     => 'is_IS',
	'messages'     => array(
		'Send me offers and news by SMS'                  => 'Senda mér tilboð og fréttir með SMS',
		'Gift card'                                       => 'Gjafabréf',
		'Gift card ····%s'                                => 'Gjafabréf ····%s',
		'Gift card code'                                  => 'Kóði gjafabréfs',
		'Apply'                                           => 'Nota',
		'Remove'                                          => 'Fjarlægja',
		'····%1$s: %2$s applied'                          => '····%1$s: %2$s notað',
		'····%1$s: %2$s applied (balance %3$s)'           => '····%1$s: %2$s notað (inneign %3$s)',
		'This gift card code is not valid.'               => 'Þessi gjafabréfskóði er ekki gildur.',
		'Too many attempts. Please wait a few minutes and try again.' => 'Of margar tilraunir. Bíddu í nokkrar mínútur og reyndu aftur.',
		'Gift cards cannot be used to buy gift cards.'    => 'Ekki er hægt að nota gjafabréf til að kaupa gjafabréf.',
		'You can use at most %d gift cards per order.'    => 'Þú getur notað að hámarki %d gjafabréf í hverri pöntun.',
		'Gift cards are not available right now.'         => 'Gjafabréf eru ekki í boði eins og er.',
		'Your gift card balance has changed. Please re-enter your gift card and try again.' => 'Inneign gjafabréfsins hefur breyst. Sláðu kóðann inn aftur og reyndu á ný.',
		'Recipient email (optional)'                      => 'Netfang viðtakanda (valfrjálst)',
		'Leave empty to receive the gift card yourself.'  => 'Skildu eftir autt til að fá gjafabréfið sjálf/ur.',
		'Recipient name (optional)'                       => 'Nafn viðtakanda (valfrjálst)',
		'From (optional)'                                 => 'Frá (valfrjálst)',
		'Message (optional)'                              => 'Kveðja (valfrjálst)',
		'Send on (optional)'                              => 'Senda dags. (valfrjálst)',
		'Gift card recipient'                             => 'Viðtakandi gjafabréfs',
		'Recipient name'                                  => 'Nafn viðtakanda',
		'From'                                            => 'Frá',
		'Message'                                         => 'Kveðja',
		'Send on'                                         => 'Senda dags.',
		'Please enter a valid recipient email address.'   => 'Sláðu inn gilt netfang viðtakanda.',
		'The gift card message can be at most %d characters.' => 'Kveðjan má vera að hámarki %d stafir.',
		'Please choose a send date between today and one year from now.' => 'Veldu sendingardag frá deginum í dag og allt að ári fram í tímann.',
		'Issued gift card ····%1$s (%2$s).'               => 'Gjafabréf ····%1$s gefið út (%2$s).',
		'Paid %1$s with gift card ····%2$s.'              => 'Greitt %1$s með gjafabréfi ····%2$s.',
		'Released %1$s back to gift card ····%2$s.'       => '%1$s skilað aftur á gjafabréf ····%2$s.',
		'Refunded %1$s to gift card ····%2$s.'            => '%1$s endurgreitt á gjafabréf ····%2$s.',
		'Removed %1$s from gift card ····%2$s after refund.' => '%1$s tekið af gjafabréfi ····%2$s eftir endurgreiðslu.',
		'Gift card purchase refunded (refund #%d).'       => 'Kaup á gjafabréfi endurgreidd (endurgreiðsla #%d).',
		'Gift card payment could not be reserved: the card balance changed. The gift card was removed from this order.' => 'Ekki tókst að taka frá greiðslu af gjafabréfi: inneignin hafði breyst. Gjafabréfið var fjarlægt úr pöntuninni.',
		'Gift cards were not issued because gift cards are turned off in Storedash. Issue them by hand from Storedash if needed.' => 'Gjafabréf voru ekki gefin út því slökkt er á gjafabréfum í Storedash. Gefðu þau út handvirkt í Storedash ef þarf.',
		'Gift card refund: %s had already been spent from the refunded gift card(s) and could not be taken back. Please check this refund.' => 'Endurgreiðsla gjafabréfs: búið var að nota %s af endurgreiddu gjafabréfi/gjafabréfum og ekki var hægt að taka það til baka. Vinsamlegast yfirfarðu endurgreiðsluna.',
		'This order contains gift cards, but the refund did not include the gift card lines, so no gift card balance was changed. Adjust the cards in Storedash if needed.' => 'Pöntunin inniheldur gjafabréf en endurgreiðslan náði ekki til gjafabréfalínanna, svo inneign gjafabréfa var ekki breytt. Leiðréttu gjafabréfin í Storedash ef þarf.',
		'Gift card could not be charged again, so the order total is now %s and has not been paid. Collect the payment before shipping.' => 'Ekki tókst að skuldfæra gjafabréfið aftur, svo heildarupphæð pöntunar er nú %s og hún er ógreidd. Innheimtu greiðsluna áður en pöntunin er send.',
		'Sell this product as a Storedash gift card. Each unit bought issues its own code worth the price paid. Gift cards are virtual and not taxed at sale (VAT is charged when the card is used).' => 'Selja þessa vöru sem Storedash gjafabréf. Hvert keypt eintak fær eigin kóða að verðmæti kaupverðsins. Gjafabréf eru rafræn og ekki skattlögð við sölu (VSK er innheimtur þegar gjafabréfið er notað).',
		'Arrives {date}'                                  => 'Kemur {date}',
		'Arrives {from}–{to}'                             => 'Kemur {from}–{to}',
		'Ready for pickup {date}'                         => 'Hægt að sækja {date}',
		'Add {amount} more for free shipping'             => 'Bættu {amount} við til að fá fría sendingu',
		"You've unlocked free shipping"                   => 'Þú hefur fengið fría sendingu',
		// Back-in-stock waitlist: notification channel choice.
		'How should we tell you?'                         => 'Hvernig viltu fá að vita?',
		'Email'                                           => 'Tölvupóstur',
		'SMS'                                             => 'SMS',
		'Both'                                            => 'Bæði',
		'Mobile number'                                   => 'Farsímanúmer',
		'Please enter your phone number to get a text message.' => 'Sláðu inn símanúmer til að fá SMS.',
		'Please enter a valid phone number.'              => 'Sláðu inn gilt símanúmer.',
		'Please enter your email address.'                => 'Sláðu inn netfangið þitt.',
		// Rewards credit ("Inneign", as in the credit emails).
		'Rewards credit'                                  => 'Inneign',
		'Available: %s'                                   => 'Til ráðstöfunar: %s',
		'%1$s expires %2$s'                               => '%1$s rennur út %2$s',
		'Use my rewards credit'                           => 'Nota inneignina mína',
		'Use my rewards credit (available: %s)'           => 'Nota inneignina mína (til ráðstöfunar: %s)',
		'Amount to use'                                   => 'Upphæð sem á að nota',
		'Leave empty to use up to %s.'                    => 'Skildu eftir autt til að nota allt að %s.',
		'Rewards credit cannot be used on this order.'    => 'Ekki er hægt að nota inneign í þessari pöntun.',
		'Your rewards credit choice could not be saved. Please try again.' => 'Ekki tókst að vista valið á inneigninni. Reyndu aftur.',
		'Please log in to use rewards credit.'            => 'Skráðu þig inn til að nota inneign.',
		'Your rewards credit balance no longer covers the amount applied. Please refresh the page and try again.' => 'Inneignin þín dugar ekki lengur fyrir upphæðinni sem var valin. Endurhladdu síðuna og reyndu aftur.',
		'Rewards credit could not be applied. Please try again.' => 'Ekki tókst að nota inneignina. Reyndu aftur.',
		'The rewards credit used on this order is no longer available, so the order cannot be paid right now. Please try again later or place a new order.' => 'Inneignin sem notuð var í þessari pöntun er ekki lengur til staðar og því er ekki hægt að greiða pöntunina núna. Reyndu aftur síðar eða gerðu nýja pöntun.',
		'Create an account below to earn rewards credit on eligible purchases.' => 'Stofnaðu aðgang hér fyrir neðan til að fá inneign þegar þú kaupir vörur sem veita inneign.',
		'Claim rewards credit for your earlier orders. They will be added to the account %s.' => 'Sæktu inneign fyrir fyrri pantanir þínar. Þeim verður bætt við aðganginn %s.',
		'Claim my rewards credit'                         => 'Sækja inneignina mína',
		'Log in to the account you just created to claim your rewards credit.' => 'Skráðu þig inn á aðganginn sem þú varst að stofna til að sækja inneignina þína.',
		'Your earlier orders were added to your account, with %s in rewards credit.' => 'Fyrri pantanir þínar eru komnar á aðganginn þinn, ásamt %s í inneign.',
		'Your earlier orders were added to your account.' => 'Fyrri pantanir þínar eru komnar á aðganginn þinn.',
		'Your session has expired. Please open the link from the email again.' => 'Lotan er runnin út. Opnaðu hlekkinn í tölvupóstinum aftur.',
		'Too many attempts. Please try again shortly.'    => 'Of margar tilraunir. Reyndu aftur eftir smástund.',
		'This claim link has expired.'                    => 'Þessi hlekkur er útrunninn.',
		'This claim link has already been used.'          => 'Þessi hlekkur hefur þegar verið notaður.',
		'Some orders could not be added. Please open the link again.' => 'Ekki tókst að bæta öllum pöntunum við. Opnaðu hlekkinn aftur.',
		'This claim link is not valid for the account you are logged in to.' => 'Þessi hlekkur gildir ekki fyrir innskráða aðganginn.',
	),
);
