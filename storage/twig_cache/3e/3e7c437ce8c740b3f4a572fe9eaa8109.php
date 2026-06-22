<?php

use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Extension\CoreExtension;
use Twig\Extension\SandboxExtension;
use Twig\Markup;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Source;
use Twig\Template;
use Twig\TemplateWrapper;

/* home.html.twig */
class __TwigTemplate_0b2d5deea57a6d14b32a7752f06738f0 extends Template
{
    private Source $source;
    /**
     * @var array<string, Template>
     */
    private array $macros = [];

    public function __construct(Environment $env)
    {
        parent::__construct($env);

        $this->source = $this->getSourceContext();

        $this->blocks = [
            'title' => [$this, 'block_title'],
            'description' => [$this, 'block_description'],
            'content' => [$this, 'block_content'],
        ];
    }

    protected function doGetParent(array $context): bool|string|Template|TemplateWrapper
    {
        // line 1
        return "layouts/base.html.twig";
    }

    protected function doDisplay(array $context, array $blocks = []): iterable
    {
        $macros = $this->macros;
        $this->parent = $this->load("layouts/base.html.twig", 1);
        yield from $this->parent->unwrap()->yield($context, array_merge($this->blocks, $blocks));
    }

    // line 2
    /**
     * @return iterable<null|scalar|\Stringable>
     */
    public function block_title(array $context, array $blocks = []): iterable
    {
        $macros = $this->macros;
        yield $this->env->getRuntime('Twig\Runtime\EscaperRuntime')->escape(($context["app_name"] ?? null), "html", null, true);
        yield from [];
    }

    // line 3
    /**
     * @return iterable<null|scalar|\Stringable>
     */
    public function block_description(array $context, array $blocks = []): iterable
    {
        $macros = $this->macros;
        yield "Güvenli, gizlilik odaklı alışveriş platformu.";
        yield from [];
    }

    // line 5
    /**
     * @return iterable<null|scalar|\Stringable>
     */
    public function block_content(array $context, array $blocks = []): iterable
    {
        $macros = $this->macros;
        // line 6
        yield "<div class=\"container\">

  ";
        // line 9
        yield "  ";
        if ((Twig\Extension\CoreExtension::length($this->env->getCharset(), ($context["home_boxes"] ?? null)) > 0)) {
            // line 10
            yield "    <div class=\"home-boxes\" style=\"margin-top:2rem\">
      ";
            // line 11
            $context['_parent'] = $context;
            $context['_seq'] = CoreExtension::ensureTraversable(($context["home_boxes"] ?? null));
            foreach ($context['_seq'] as $context["_key"] => $context["box"]) {
                // line 12
                yield "        ";
                if ((CoreExtension::getAttribute($this->env, $this->source, $context["box"], "image", [], "any", false, false, false, 12) && CoreExtension::getAttribute($this->env, $this->source, $context["box"], "url", [], "any", false, false, false, 12))) {
                    // line 13
                    yield "          <a href=\"";
                    yield $this->env->getRuntime('Twig\Runtime\EscaperRuntime')->escape(CoreExtension::getAttribute($this->env, $this->source, $context["box"], "url", [], "any", false, false, false, 13), "html", null, true);
                    yield "\" class=\"home-box\">
            <img src=\"";
                    // line 14
                    yield $this->env->getRuntime('Twig\Runtime\EscaperRuntime')->escape(CoreExtension::getAttribute($this->env, $this->source, $context["box"], "image", [], "any", false, false, false, 14), "html", null, true);
                    yield "\" alt=\"";
                    yield $this->env->getRuntime('Twig\Runtime\EscaperRuntime')->escape(((CoreExtension::getAttribute($this->env, $this->source, $context["box"], "label", [], "any", true, true, false, 14)) ? (Twig\Extension\CoreExtension::default(CoreExtension::getAttribute($this->env, $this->source, $context["box"], "label", [], "any", false, false, false, 14), "")) : ("")), "html", null, true);
                    yield "\" loading=\"lazy\">
            ";
                    // line 15
                    if ((($tmp = CoreExtension::getAttribute($this->env, $this->source, $context["box"], "label", [], "any", false, false, false, 15)) && $tmp instanceof Markup ? (string) $tmp : $tmp)) {
                        // line 16
                        yield "              <div class=\"home-box__label\">";
                        yield $this->env->getRuntime('Twig\Runtime\EscaperRuntime')->escape(CoreExtension::getAttribute($this->env, $this->source, $context["box"], "label", [], "any", false, false, false, 16), "html", null, true);
                        yield "</div>
            ";
                    }
                    // line 18
                    yield "          </a>
        ";
                }
                // line 20
                yield "      ";
            }
            $_parent = $context['_parent'];
            unset($context['_seq'], $context['_key'], $context['box'], $context['_parent']);
            $context = array_intersect_key($context, $_parent) + $_parent;
            // line 21
            yield "    </div>
  ";
        }
        // line 23
        yield "
</div>
";
        yield from [];
    }

    /**
     * @codeCoverageIgnore
     */
    public function getTemplateName(): string
    {
        return "home.html.twig";
    }

    /**
     * @codeCoverageIgnore
     */
    public function isTraitable(): bool
    {
        return false;
    }

    /**
     * @codeCoverageIgnore
     */
    public function getDebugInfo(): array
    {
        return array (  132 => 23,  128 => 21,  122 => 20,  118 => 18,  112 => 16,  110 => 15,  104 => 14,  99 => 13,  96 => 12,  92 => 11,  89 => 10,  86 => 9,  82 => 6,  75 => 5,  64 => 3,  53 => 2,  42 => 1,);
    }

    public function getSourceContext(): Source
    {
        return new Source("", "home.html.twig", "/var/www/html/app/templates/home.html.twig");
    }
}
