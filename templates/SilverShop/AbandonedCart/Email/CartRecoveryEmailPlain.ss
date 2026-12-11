$ShopName

<%t SilverShop\AbandonedCart.EmailHeading "You left something in your cart" %>

<%t SilverShop\AbandonedCart.EmailIntro "Your cart is still here. Pick up right where you left off — we've saved your items for you." %>

<% loop $Items %>- $Title ($QuantityText) — $LineTotal.Nice
<% loop $Details %>  $Text
<% end_loop %><% end_loop %>
<%t SilverShop\AbandonedCart.CartTotal "Cart total" %>: $CartTotal.Nice

<%t SilverShop\AbandonedCart.EmailButton "Return to your cart" %>: $ResumeLink

<% if $ConsentSource == 'checkout' %><%t SilverShop\AbandonedCart.EmailReasonCheckout "You get this because you asked for a reminder when ordering." %><% else_if $ConsentSource == 'newsletter' %><%t SilverShop\AbandonedCart.EmailReasonNewsletter "You get this because you signed up for our emails." %><% else %><%t SilverShop\AbandonedCart.EmailUnsubIntro "You received this because you left items in your cart at our store." %><% end_if %>
<%t SilverShop\AbandonedCart.UnsubscribeLabel "Unsubscribe" %>: $UnsubscribeLink
